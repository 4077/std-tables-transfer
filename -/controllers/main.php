<?php namespace std\tablesTransfer\controllers;

class Main extends \Controller
{
    private $sourceEnvName;

    private $targetEnvName;

    private $sourceEnvFullName;

    private $targetEnvFullName;

    private $sourceEnvConfig;

    private $targetEnvConfig;

    private $log;

    public function __create()
    {
        $this->log = \std\log('std/tables_transfer');

        if ($direction = $this->data('direction')) {
            if ($envs = $this->parseDirection($direction)) {
                [$this->sourceEnvName, $this->targetEnvName] = $envs;
            }
        } else {
            $this->sourceEnvName = trim((string)$this->data('source'));
            $this->targetEnvName = trim((string)$this->data('target'));
        }

        $errors = [];

        if (!$this->sourceEnvName) {
            $errors[] = 'source not defined';
        } else {
            $this->sourceEnvFullName = app()->getEnvFullName($this->sourceEnvName);
            $this->sourceEnvConfig = app()->getEnvConfig($this->sourceEnvName);
        }

        if (!$this->targetEnvName) {
            $errors[] = 'target not defined';
        } else {
            $this->targetEnvFullName = app()->getEnvFullName($this->targetEnvName);
            $this->targetEnvConfig = app()->getEnvConfig($this->targetEnvName);
        }

        if (!$errors) {
            if ($this->sourceEnvFullName == $this->targetEnvFullName) {
                $errors[] = 'source and target are same';
            }
        }

        if ($errors) {
            $errorLines = [];

            foreach ($errors as $n => $error) {
                $errorLines[] = ($n > 0 ? str_repeat(' ', 32) : '') . $error;
            }

            $this->log->row('\1;error:\; ' . implode("\n", $errorLines) . '\239;');

            $this->lock($error);
        }
    }

    private function parseDirection($direction)
    {
        $direction = preg_replace('/\s+/', ' ', trim($direction));

        $exploded = explode(' ', $direction);

        if (count($exploded) == 2) {
            return $exploded;
        }
    }

    public function run()
    {
        $startCarbon = \Carbon\Carbon::now();

        $sourceEnvFullName = $this->sourceEnvFullName;
        $targetEnvFullName = $this->targetEnvFullName;

        $currentEnvFullName = app()->getEnvFullName();

        $tables = l2a($this->data('tables'));
        diff($tables, '');

        if (count($tables)) {
            $this->log->sep(2);
            $this->log->row('\39;' . $sourceEnvFullName . ' \197;' . $targetEnvFullName . '\;');

            //
            // SOURCE
            //

            $sourceSsh = $this->getSsh($this->sourceEnvConfig);

            $sourceIsRemote = $sourceEnvFullName != $currentEnvFullName;
            $sourceOnDocker = ap($this->sourceEnvConfig, 'docker/use');

            $sourceInternalRoot = $this->getRoot($this->sourceEnvConfig);
            $sourceHostRoot = ap($this->sourceEnvConfig, 'app/root');

            // mdir

            if ($sourceIsRemote) {
                if ($sourceOnDocker) {
                    $root = $sourceInternalRoot;
                } else {
                    $root = $sourceHostRoot;
                }

                $sourceMdirCommand = 'mkdir -p /' . path($root, path_slice($this->getFilePath(), 0, -1));

                $sourceMdirCommand = $this->wrapDocker($this->sourceEnvConfig, $sourceMdirCommand);
                $sourceMdirCommand = $this->wrapSsh($sourceSsh, $sourceMdirCommand);

            } else {
                $sourceMdirCommand = 'mkdir -p /' . path($sourceInternalRoot, path_slice($this->getFilePath(), 0, -1));
            }

            // dump

            $sourceDbConfig = ap($this->sourceEnvConfig, 'mysql/connections/' . ($this->data('source_database') ?: 'default'));

            /*
             * --skip-ssl: клиент MariaDB 11.4+ включает SSL и проверку сертификата по умолчанию,
             * а у MySQL/MariaDB в docker самоподписанный сертификат — без этого дамп и импорт
             * падают с "Certificate verification failure: The certificate is NOT trusted".
             */
            $sourceDumpCommand = 'mysqldump --single-transaction --skip-lock-tables --skip-ssl'
                . ' -h ' . $sourceDbConfig['host']
                . ' -u ' . $sourceDbConfig['user']
                . ' -p' . $sourceDbConfig['pass']
                . ' ' . $sourceDbConfig['name']
                . ' ' . implode(' ', $tables);

            if ($sourceIsRemote) {
                $sourceDumpCommand .= ' > /' . path($sourceHostRoot, $this->getFilePath());

                $sourceDumpCommand = $this->wrapDocker($this->sourceEnvConfig, $sourceDumpCommand);
                $sourceDumpCommand = $this->wrapSsh($sourceSsh, $sourceDumpCommand);
            } else {
                if ($sourceOnDocker) {
                    $root = $sourceInternalRoot;
                } else {
                    $root = $sourceHostRoot;
                }

                /*
                 * добавил tail +2 из-за ошибки ERROR at line 1: Unknown command "-"
                 * https://habr.com/ru/articles/824490/
                 *
                 * test -s — чтобы провал mysqldump не терялся: в пайпе код возврата берётся
                 * от tail, а не от mysqldump, и пустой дамп иначе выглядит как успех.
                 */
                $sourceDumpCommand .= ' | tail +2 > /' . path($root, $this->getFilePath())
                    . ' && test -s /' . path($root, $this->getFilePath());
            }

            // delete dump file

            if ($sourceIsRemote) {
                if ($sourceOnDocker) {
                    $root = $sourceInternalRoot;
                } else {
                    $root = $sourceHostRoot;
                }

                $sourceRmDumpFileCommand = 'rm /' . path($root, $this->getFilePath());

                $sourceRmDumpFileCommand = $this->wrapDocker($this->sourceEnvConfig, $sourceRmDumpFileCommand);
                $sourceRmDumpFileCommand = $this->wrapSsh($sourceSsh, $sourceRmDumpFileCommand);

            } else {
                $sourceRmDumpFileCommand = 'rm /' . path($root, $this->getFilePath());
            }

            //
            // TARGET
            //

            $targetSsh = $this->getSsh($this->targetEnvConfig);

            $targetIsRemote = $targetEnvFullName != $currentEnvFullName;
            $targetOnDocker = ap($this->targetEnvConfig, 'docker/use');

            $targetInternalRoot = $this->getRoot($this->targetEnvConfig);
            $targetHostRoot = ap($this->targetEnvConfig, 'app/root');

            // mdir

            if ($targetIsRemote) {
                if ($targetOnDocker) {
                    $root = $targetInternalRoot;
                } else {
                    $root = $targetHostRoot;
                }

                $targetMdirCommand = 'mkdir -p /' . path($root, path_slice($this->getFilePath(), 0, -1));

                $targetMdirCommand = $this->wrapDocker($this->targetEnvConfig, $targetMdirCommand);
                $targetMdirCommand = $this->wrapSsh($targetSsh, $targetMdirCommand);

            } else {
                $targetMdirCommand = 'mkdir -p /' . path($targetInternalRoot, path_slice($this->getFilePath(), 0, -1));
            }

            // import

            $targetDbConfig = ap($this->targetEnvConfig, 'mysql/connections/' . ($this->data('target_database') ?: 'default'));

            $targetImportCommand = 'mysql --skip-ssl'
                . ' -h ' . $targetDbConfig['host']
                . ' -u ' . $targetDbConfig['user']
                . ' -p' . $targetDbConfig['pass']
                . ' ' . $targetDbConfig['name'];

            if ($targetIsRemote) {
                $targetImportCommand .= ' < /' . path($targetHostRoot, $this->getFilePath());

                $targetImportCommand = $this->wrapDocker($this->targetEnvConfig, $targetImportCommand);
                $targetImportCommand = $this->wrapSsh($targetSsh, $targetImportCommand);
            } else {
                if ($targetOnDocker) {
                    $root = $targetInternalRoot;
                } else {
                    $root = $targetHostRoot;
                }

                $targetImportCommand .= ' < /' . path($root, $this->getFilePath());
            }

            // delete dump file

            if ($targetIsRemote) {
                if ($targetOnDocker) {
                    $root = $targetInternalRoot;
                } else {
                    $root = $targetHostRoot;
                }

                $targetRmDumpFileCommand = 'rm /' . path($root, $this->getFilePath());

                $targetRmDumpFileCommand = $this->wrapDocker($this->targetEnvConfig, $targetRmDumpFileCommand);
                $targetRmDumpFileCommand = $this->wrapSsh($targetSsh, $targetRmDumpFileCommand);

            } else {
                $targetRmDumpFileCommand = 'rm /' . path($root, $this->getFilePath());
            }

            //
            //
            //

            $this->exec($sourceMdirCommand);

            $this->exec($sourceDumpCommand);

            $this->exec($targetMdirCommand);

            $this->c('\std\filesTransfer~:run', [
                'source' => $sourceEnvFullName,
                'target' => $targetEnvFullName,
                'paths'  => [$this->getFilePath()],
            ]);

            $this->exec($targetImportCommand);

            $this->exec($sourceRmDumpFileCommand);

            $this->exec($targetRmDumpFileCommand);

            //
            //
            //

            $endCarbon = \Carbon\Carbon::now();

            return [
                'source'         => $sourceEnvFullName,
                'target'         => $targetEnvFullName,
                'tables'         => $tables,
                'duration'       => (int)abs($endCarbon->copy()->diffInSeconds($startCarbon)) . ' s',
                'start_datetime' => $startCarbon->format('d.m.Y H:i:s'),
                'end_datetime'   => $endCarbon->format('d.m.Y H:i:s'),
            ];
        }
    }

    private function logCommand($label, $command)
    {
        $this->log->row('\51,26; ' . $label . ' \; ' . $command);
    }

    private function exec($command)
    {
        exec($command, $output, $exitCode);

        $this->log->row($command);

        if ($exitCode) {
            $this->log->row('\1;exit code ' . $exitCode . '\239;' . ($output ? ': ' . implode("\n", $output) : ''));
        }

        return $exitCode;
    }

    private function wrapDocker($config, $command)
    {
        if (ap($config, 'docker/use')) {
            $command = 'docker exec -i ' . ap($config, 'app/name') . '_' . ap($config, 'env/name') . '_php ' . $command;
        }

        return $command;
    }

    private function wrapSsh($sshConnectionString, $command)
    {
        return 'ssh ' . $sshConnectionString . ' \'' . $command . '\'';
    }

    private function getFilePath()
    {
        return 'tmp/' . $this->_nodeId() . '/' . ($this->data('source_database') ?: 'default') . '/' . jmd5($this->data('tables')) . '.sql';
    }

    private function getAppRoot(\ewma\remoteCall\Remote $remote, $asRemote = false)
    {
        return $remote->call('\std\tablesTransfer~remote:getAppRoot:' . $asRemote);
    }

    private function getSsh($config)
    {
        return ap($config, 'env/user') . '@' . ap($config, 'env/host');
    }

    private function getRoot($config)
    {
        if (ap($config, 'docker/use')) {
            return ap($config, 'docker/services/php/root');
        } else {
            return ap($config, 'app/root');
        }
    }

    private function st($name)
    {
        start_time($name);
    }

    private function et($name, $tail = '')
    {
        $endTime = \ewma\Data\Formats\Numeric::parseDecimal(end_time($name, true), 2);

        $this->log->row($name . ' [' . $endTime . ' ms] ' . $tail);

        return $endTime;
    }
}
