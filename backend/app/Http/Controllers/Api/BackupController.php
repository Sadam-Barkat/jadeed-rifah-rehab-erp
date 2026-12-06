<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

class BackupController extends Controller
{
    private const INSERT_BATCH = 100;

    /** Admin: one-click full backup (SQL + uploaded files) streamed to the client laptop. */
    public function download(Request $request): BinaryFileResponse
    {
        if (! class_exists(ZipArchive::class)) {
            abort(500, 'Zip extension is not available on this server.');
        }

        @set_time_limit(300);
        @ini_set('memory_limit', '512M');

        $stamp = now()->format('Ymd-His');
        $workDir = storage_path('app/tmp/backup-'.$stamp.'-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($workDir);

        $sqlPath = $workDir.DIRECTORY_SEPARATOR.'database.sql';
        $zipPath = $workDir.DIRECTORY_SEPARATOR.'jadeed-erp-backup-'.$stamp.'.zip';

        try {
            $this->dumpDatabase($sqlPath);

            $zip = new ZipArchive();
            if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('Could not create backup zip.');
            }

            $zip->addFile($sqlPath, 'database.sql');
            if (defined('ZipArchive::CM_DEFLATE')) {
                $zip->setCompressionName('database.sql', ZipArchive::CM_DEFLATE, 1);
            }

            $zip->addFromString(
                'README.txt',
                "Jadeed Rifah Rehab ERP backup\nCreated: ".now()->toDateTimeString()." Asia/Karachi\n\n".
                "database.sql — full MySQL dump\n".
                "uploads/ — uploaded images and files (public storage)\n"
            );

            $uploadsRoot = storage_path('app/public');
            if (is_dir($uploadsRoot)) {
                $this->addDirectoryToZip($zip, $uploadsRoot, 'uploads');
            }

            $zip->close();

            Audit::log(
                'backup.download',
                'settings',
                'backup',
                null,
                'Downloaded full system backup (database + uploads)'
            );

            return response()
                ->download($zipPath, 'jadeed-erp-backup-'.$stamp.'.zip', [
                    'Content-Type' => 'application/zip',
                ])
                ->deleteFileAfterSend(true);
        } catch (\Throwable $e) {
            File::deleteDirectory($workDir);
            report($e);
            abort(500, 'Backup failed. Please try again.');
        } finally {
            if (is_file($sqlPath)) {
                @unlink($sqlPath);
            }
        }
    }

    private function dumpDatabase(string $sqlPath): void
    {
        $connection = config('database.default');
        $cfg = config("database.connections.{$connection}");

        if (($cfg['driver'] ?? '') !== 'mysql') {
            throw new \RuntimeException('Backup supports MySQL only.');
        }

        if ($this->dumpWithMysqldump($cfg, $sqlPath)) {
            return;
        }

        $this->dumpWithPhp($sqlPath);
    }

    private function dumpWithMysqldump(array $cfg, string $sqlPath): bool
    {
        $binary = $this->resolveMysqldumpBinary();
        if (! $binary) {
            return false;
        }

        $host = $cfg['host'] ?? '127.0.0.1';
        $port = (string) ($cfg['port'] ?? 3306);
        $database = $cfg['database'] ?? '';
        $username = $cfg['username'] ?? '';
        $password = (string) ($cfg['password'] ?? '');

        $args = [
            $binary,
            '--host='.$host,
            '--port='.$port,
            '--user='.$username,
            '--single-transaction',
            '--quick',
            '--skip-lock-tables',
            '--routines',
            '--triggers',
            '--default-character-set=utf8mb4',
            $database,
        ];

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $sqlPath, 'w'],
            2 => ['pipe', 'w'],
        ];

        $env = null;
        if ($password !== '') {
            $env = array_merge($_ENV, $_SERVER, ['MYSQL_PWD' => $password]);
        }

        $process = proc_open($args, $descriptors, $pipes, null, $env, ['bypass_shell' => true]);
        if (! is_resource($process)) {
            return false;
        }

        fclose($pipes[0]);
        stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $code = proc_close($process);

        if ($code !== 0 || ! is_file($sqlPath) || filesize($sqlPath) < 32) {
            @unlink($sqlPath);

            return false;
        }

        return true;
    }

    private function resolveMysqldumpBinary(): ?string
    {
        $candidates = [
            'C:\\xampp\\mysql\\bin\\mysqldump.exe',
            'C:\\laragon\\bin\\mysql\\mysql-8.0.30-winx64\\bin\\mysqldump.exe',
            '/usr/bin/mysqldump',
            '/usr/local/bin/mysqldump',
            '/usr/local/mysql/bin/mysqldump',
        ];

        foreach ($candidates as $bin) {
            if (is_file($bin)) {
                return $bin;
            }
        }

        $isWin = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
        $cmd = $isWin ? 'where mysqldump' : 'command -v mysqldump';
        $out = [];
        @exec($cmd, $out);
        $found = trim((string) ($out[0] ?? ''));

        return $found !== '' && ($isWin || is_file($found)) ? $found : null;
    }

    private function dumpWithPhp(string $sqlPath): void
    {
        $handle = fopen($sqlPath, 'wb');
        if (! $handle) {
            throw new \RuntimeException('Could not write SQL dump.');
        }

        fwrite($handle, "-- Jadeed Rifah Rehab ERP SQL backup\n");
        fwrite($handle, '-- Generated: '.now()->toDateTimeString()."\n");
        fwrite($handle, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");

        $skipDataTables = [
            'cache',
            'cache_locks',
            'sessions',
            'jobs',
            'job_batches',
            'failed_jobs',
        ];

        $tables = collect(DB::select('SHOW TABLES'))
            ->map(fn ($row) => array_values((array) $row)[0])
            ->filter()
            ->values();

        foreach ($tables as $table) {
            $create = DB::selectOne('SHOW CREATE TABLE `'.$table.'`');
            $createSql = array_values((array) $create)[1] ?? null;
            if (! $createSql) {
                continue;
            }

            fwrite($handle, "DROP TABLE IF EXISTS `{$table}`;\n");
            fwrite($handle, $createSql.";\n\n");

            if (in_array($table, $skipDataTables, true)) {
                fwrite($handle, "-- data skipped for {$table}\n\n");
                continue;
            }

            $batch = [];
            $columnsSql = null;

            foreach (DB::table($table)->orderByRaw('1')->cursor() as $row) {
                $data = (array) $row;
                if ($columnsSql === null) {
                    $columnsSql = implode(',', array_map(
                        fn ($c) => '`'.str_replace('`', '``', $c).'`',
                        array_keys($data)
                    ));
                }

                $values = array_map(fn ($value) => $this->sqlValue($value), array_values($data));
                $batch[] = '('.implode(',', $values).')';

                if (count($batch) >= self::INSERT_BATCH) {
                    fwrite($handle, 'INSERT INTO `'.$table.'` ('.$columnsSql.') VALUES '.implode(',', $batch).";\n");
                    $batch = [];
                }
            }

            if ($batch !== [] && $columnsSql !== null) {
                fwrite($handle, 'INSERT INTO `'.$table.'` ('.$columnsSql.') VALUES '.implode(',', $batch).";\n");
            }

            fwrite($handle, "\n");
        }

        fwrite($handle, "SET FOREIGN_KEY_CHECKS=1;\n");
        fclose($handle);
    }

    private function sqlValue(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return "'".str_replace(
            ["\\", "\0", "\n", "\r", "'", '"', "\x1a"],
            ['\\\\', '\\0', '\\n', '\\r', "\\'", '\\"', '\\Z'],
            (string) $value
        )."'";
    }

    private function addDirectoryToZip(ZipArchive $zip, string $directory, string $zipPrefix): void
    {
        $directory = rtrim($directory, DIRECTORY_SEPARATOR);
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if (! $file->isFile()) {
                continue;
            }
            if ($file->getFilename() === '.gitignore') {
                continue;
            }

            $full = $file->getPathname();
            $relative = ltrim(str_replace('\\', '/', substr($full, strlen($directory))), '/');
            $entry = $zipPrefix.'/'.$relative;
            $zip->addFile($full, $entry);

            // Images are already compressed — store raw (much faster than re-deflate).
            if (defined('ZipArchive::CM_STORE')) {
                $ext = strtolower($file->getExtension());
                if (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'zip'], true)) {
                    $zip->setCompressionName($entry, ZipArchive::CM_STORE);
                } elseif (defined('ZipArchive::CM_DEFLATE')) {
                    $zip->setCompressionName($entry, ZipArchive::CM_DEFLATE, 1);
                }
            }
        }
    }
}
