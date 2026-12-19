<?php

namespace App\Ext\Backup;

use Illuminate\Support\Facades\DB;

/**
 * Writes a gzipped SQL dump of the default MySQL connection, with mysqldump
 * when available and otherwise with a pure-PHP fallback that streams rows.
 */
class DatabaseDumper
{
    const CHUNK_ROWS = 500;

    private $connection;

    public function __construct(?string $connection = null)
    {
        $this->connection = $connection ?? config('database.default');
    }

    /**
     * @param string $driver auto | mysqldump | php
     * @return string the driver that was used
     */
    public function dump(string $target, string $driver = 'auto', ?string $binary = null): string
    {
        $binary = $binary ?: self::findMysqldump();
        if ($driver === 'mysqldump' || ($driver === 'auto' && $binary)) {
            if (!$binary) {
                throw new \RuntimeException('mysqldump not found');
            }
            $this->dumpWithMysqldump($target, $binary);
            return 'mysqldump';
        }
        $this->dumpWithPhp($target);
        return 'php';
    }

    public static function findMysqldump(): ?string
    {
        foreach (['mysqldump', 'mariadb-dump'] as $name) {
            foreach (explode(PATH_SEPARATOR, (string)getenv('PATH') ?: '/usr/bin:/usr/local/bin') as $dir) {
                $path = rtrim($dir, '/') . '/' . $name;
                if ($dir !== '' && is_file($path) && is_executable($path)) {
                    return $path;
                }
            }
        }
        return null;
    }

    private function config(): array
    {
        $config = config("database.connections.{$this->connection}");
        if (!$config || ($config['driver'] ?? '') !== 'mysql') {
            throw new \RuntimeException('backup supports the mysql connection only');
        }
        return $config;
    }

    private function dumpWithMysqldump(string $target, string $binary): void
    {
        $config = $this->config();
        $args = [
            $binary,
            '--single-transaction',
            '--quick',
            '--routines',
            '--triggers',
            '--no-tablespaces',
            '--default-character-set=utf8mb4',
            '--user=' . $config['username'],
        ];
        if (!empty($config['unix_socket'])) {
            $args[] = '--socket=' . $config['unix_socket'];
        } else {
            $args[] = '--host=' . $config['host'];
            $args[] = '--port=' . ($config['port'] ?? 3306);
        }
        $args[] = '--';
        $args[] = $config['database'];

        // password through the environment, never on the command line (visible in ps)
        $env = array_merge(getenv(), ['MYSQL_PWD' => (string)($config['password'] ?? '')]);
        $errFile = tempnam(sys_get_temp_dir(), 'v2bdump');
        $process = proc_open($args, [1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']], $pipes, null, $env);
        if (!is_resource($process)) {
            @unlink($errFile);
            throw new \RuntimeException('could not start mysqldump');
        }
        $gz = gzopen($target, 'wb6');
        if ($gz === false) {
            fclose($pipes[1]);
            proc_close($process);
            @unlink($errFile);
            throw new \RuntimeException("cannot write {$target}");
        }
        while (!feof($pipes[1])) {
            $chunk = fread($pipes[1], 1 << 16);
            if ($chunk === false) break;
            if ($chunk !== '') gzwrite($gz, $chunk);
        }
        gzclose($gz);
        fclose($pipes[1]);
        $code = proc_close($process);
        $stderr = (string)@file_get_contents($errFile);
        @unlink($errFile);
        if ($code !== 0) {
            @unlink($target);
            throw new \RuntimeException('mysqldump failed (exit ' . $code . '): ' . trim(mb_substr($stderr, 0, 500)));
        }
    }

    private function dumpWithPhp(string $target): void
    {
        $config = $this->config();
        $db = DB::connection($this->connection);
        $pdo = $db->getPdo();
        $gz = gzopen($target, 'wb6');
        if ($gz === false) {
            throw new \RuntimeException("cannot write {$target}");
        }
        try {
            gzwrite($gz, "-- v2board backup (php dumper)\n-- database: {$config['database']}\n-- created: " . gmdate('c') . "\n\n"
                . "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");
            $tables = $db->select("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'");
            foreach ($tables as $row) {
                $table = array_values((array)$row)[0];
                $quoted = '`' . str_replace('`', '``', $table) . '`';
                $create = (array)$db->selectOne("SHOW CREATE TABLE {$quoted}");
                gzwrite($gz, "DROP TABLE IF EXISTS {$quoted};\n" . $create['Create Table'] . ";\n\n");

                $columns = null;
                $batch = [];
                // unbuffered, so big tables are streamed instead of loaded into memory
                $buffered = $pdo->getAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
                $pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
                try {
                    $statement = $pdo->query("SELECT * FROM {$quoted}");
                    while (($record = $statement->fetch(\PDO::FETCH_ASSOC)) !== false) {
                        if ($columns === null) {
                            $columns = implode(', ', array_map(function ($c) {
                                return '`' . str_replace('`', '``', $c) . '`';
                            }, array_keys($record)));
                        }
                        $batch[] = '(' . implode(', ', array_map(function ($value) use ($pdo) {
                            return self::literal($pdo, $value);
                        }, $record)) . ')';
                        if (count($batch) >= self::CHUNK_ROWS) {
                            gzwrite($gz, "INSERT INTO {$quoted} ({$columns}) VALUES\n" . implode(",\n", $batch) . ";\n");
                            $batch = [];
                        }
                    }
                    $statement->closeCursor();
                } finally {
                    $pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $buffered);
                }
                if ($batch) {
                    gzwrite($gz, "INSERT INTO {$quoted} ({$columns}) VALUES\n" . implode(",\n", $batch) . ";\n");
                }
                gzwrite($gz, "\n");
            }
            gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n");
        } catch (\Throwable $e) {
            gzclose($gz);
            @unlink($target);
            throw $e;
        }
        gzclose($gz);
    }

    private static function literal(\PDO $pdo, $value): string
    {
        if ($value === null) return 'NULL';
        if (is_int($value) || is_float($value)) return (string)$value;
        $value = (string)$value;
        if ($value !== '' && !mb_check_encoding($value, 'UTF-8')) {
            return '0x' . bin2hex($value); // binary data
        }
        return $pdo->quote($value);
    }
}
