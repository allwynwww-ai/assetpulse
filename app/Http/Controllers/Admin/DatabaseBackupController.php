<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Streams a full SQL dump of the database for the platform Super Admin.
 *
 * The dump is generated inside the web service, which can reach the database
 * (Neon Postgres in production). Direct connections from a developer machine
 * or agent box are not always possible, so this is the supported backup path.
 */
class DatabaseBackupController extends Controller
{
    public function show(Request $request): StreamedResponse
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);

        $generatedAt = now('Asia/Kolkata');
        $filename = 'assetpulse-backup-'.$generatedAt->format('Ymd-Hi').'.sql';
        $path = $this->writeDump($generatedAt);

        $this->auditDownload($request, $filename, $generatedAt);

        return response()->streamDownload(function () use ($path) {
            try {
                $stream = fopen($path, 'rb');
                if ($stream === false) {
                    return;
                }
                fpassthru($stream);
                fclose($stream);
            } finally {
                @unlink($path);
            }
        }, $filename, [
            'Content-Type' => 'application/sql; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function auditDownload(Request $request, string $filename, \DateTimeInterface $generatedAt): void
    {
        $user = $request->user();

        AuditLog::create([
            'company_id' => null,
            'user_id' => $user->id,
            'user_name' => $user->name,
            'event' => 'backup_downloaded',
            'auditable_type' => User::class,
            'auditable_id' => $user->id,
            'auditable_label' => mb_substr($filename, 0, 250),
            'new_values' => [
                'filename' => $filename,
                'generated_at' => $generatedAt->format('Y-m-d H:i:s').' IST',
            ],
            'url' => mb_substr($request->fullUrl(), 0, 2000),
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 500),
        ]);
    }

    private function writeDump(\DateTimeInterface $generatedAt): string
    {
        $path = tempnam(sys_get_temp_dir(), 'apbk');
        if ($path === false) {
            abort(500, 'Could not create a temporary backup file.');
        }

        try {
            $header = $this->commentHeader($generatedAt);
            $dumped = false;

            if (DB::getDriverName() === 'pgsql') {
                $dumped = $this->tryPgDump($path, $header);
            }

            if (! $dumped) {
                $fh = fopen($path, 'wb');
                if ($fh === false) {
                    throw new \RuntimeException('Could not open the temporary backup file.');
                }
                try {
                    fwrite($fh, $header);
                    if (DB::getDriverName() === 'pgsql') {
                        $this->writePostgresDump($fh);
                    } else {
                        $this->writeGenericDump($fh);
                    }
                } finally {
                    fclose($fh);
                }
            }
        } catch (Throwable $e) {
            @unlink($path);
            report($e);
            abort(500, 'The database backup could not be generated.');
        }

        return $path;
    }

    private function tryPgDump(string $path, string $header): bool
    {
        $binary = $this->pgDumpBinary();
        if ($binary === null) {
            return false;
        }

        $env = $this->pgDumpEnv();
        if ($env === null) {
            return false;
        }

        file_put_contents($path, $header);

        $process = new Process(
            [$binary, '--no-owner', '--no-acl', '--schema=public', '--format=plain'],
            null,
            $env,
        );
        $process->setTimeout(100);
        $process->run(function (string $type, string $buffer) use ($path) {
            if ($type === Process::OUT) {
                file_put_contents($path, $buffer, FILE_APPEND);
            }
        });

        if (! $process->isSuccessful()) {
            return false;
        }

        return filesize($path) > strlen($header);
    }

    private function pgDumpBinary(): ?string
    {
        foreach ([
            '/usr/lib/postgresql/17/bin/pg_dump',
            '/usr/bin/pg_dump',
            'pg_dump',
        ] as $candidate) {
            if ($candidate === 'pg_dump') {
                $process = new Process(['which', 'pg_dump']);
                $process->run();
                if ($process->isSuccessful()) {
                    $found = trim($process->getOutput());

                    return $found !== '' ? $found : null;
                }

                continue;
            }
            if (is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Build a pg_dump environment from the Laravel connection. Never log this.
     *
     * @return array<string, string>|null
     */
    private function pgDumpEnv(): ?array
    {
        $cfg = config('database.connections.'.config('database.default'), []);
        $host = (string) ($cfg['host'] ?? '127.0.0.1');
        $port = (string) ($cfg['port'] ?? '5432');
        $user = (string) ($cfg['username'] ?? '');
        $password = (string) ($cfg['password'] ?? '');
        $database = (string) ($cfg['database'] ?? '');
        $sslmode = (string) ($cfg['sslmode'] ?? 'prefer');

        if (! empty($cfg['url']) && is_string($cfg['url'])) {
            $parts = parse_url($cfg['url']);
            if (is_array($parts)) {
                $host = $parts['host'] ?? $host;
                $port = isset($parts['port']) ? (string) $parts['port'] : $port;
                $user = isset($parts['user']) ? rawurldecode($parts['user']) : $user;
                $password = isset($parts['pass']) ? rawurldecode($parts['pass']) : $password;
                $database = isset($parts['path']) ? ltrim($parts['path'], '/') : $database;
                if (! empty($parts['query'])) {
                    parse_str($parts['query'], $query);
                    if (! empty($query['sslmode'])) {
                        $sslmode = (string) $query['sslmode'];
                    }
                }
            }
        }

        if ($database === '' || $user === '') {
            return null;
        }

        return [
            'PATH' => getenv('PATH') ?: '/usr/lib/postgresql/17/bin:/usr/bin:/bin',
            'PGHOST' => $host,
            'PGPORT' => $port,
            'PGUSER' => $user,
            'PGPASSWORD' => $password,
            'PGDATABASE' => $database,
            'PGSSLMODE' => $sslmode,
            'PGCLIENTENCODING' => 'UTF8',
            'LC_ALL' => 'C',
        ];
    }

    private function commentHeader(\DateTimeInterface $generatedAt): string
    {
        $lines = [
            '-- AssetPulse database backup',
            '-- Downloaded by a platform Super Admin from the application.',
            '-- Generated: '.$generatedAt->format('Y-m-d H:i:s').' IST (Asia/Kolkata)',
            '-- Schema: public (or the default schema on this connection)',
            '--',
            '-- Per-table row counts at backup time:',
        ];

        $counts = $this->tableCounts();
        if ($counts === []) {
            $lines[] = '--   (none)';
        }
        foreach ($counts as $table => $count) {
            $lines[] = '--   '.$table.': '.$count;
        }

        $lines[] = '--';
        $lines[] = '-- Assets per company (all rows in assets, including soft-deleted):';
        $perCompany = $this->assetsPerCompany();
        if ($perCompany === []) {
            $lines[] = '--   (none)';
        }
        foreach ($perCompany as $row) {
            $lines[] = '--   '.$this->oneLine($row->name ?? '(unknown)').': '.(int) $row->c;
        }
        $lines[] = '--';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * @return array<string, int>
     */
    private function tableCounts(): array
    {
        $counts = [];
        foreach ($this->tableNames() as $table) {
            $counts[$table] = (int) DB::selectOne('SELECT COUNT(*) AS c FROM '.$this->ident($table))->c;
        }

        return $counts;
    }

    /**
     * @return list<object>
     */
    private function assetsPerCompany(): array
    {
        $tables = $this->tableNames();
        if (! in_array('assets', $tables, true) || ! in_array('companies', $tables, true)) {
            return [];
        }

        return DB::select(
            'SELECT c.name AS name, COUNT(a.id) AS c
             FROM '.$this->ident('companies').' c
             LEFT JOIN '.$this->ident('assets').' a ON a.company_id = c.id
             GROUP BY c.id, c.name
             ORDER BY c.name'
        );
    }

    /**
     * @return list<string>
     */
    private function tableNames(): array
    {
        $driver = DB::getDriverName();
        if ($driver === 'pgsql') {
            return array_map(
                fn ($r) => $r->name,
                DB::select("SELECT tablename AS name FROM pg_tables WHERE schemaname = 'public' ORDER BY tablename")
            );
        }
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            return array_map(
                fn ($r) => $r->name,
                DB::select('SELECT table_name AS name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = ? ORDER BY table_name', ['BASE TABLE'])
            );
        }
        if ($driver === 'sqlite') {
            return array_map(
                fn ($r) => $r->name,
                DB::select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")
            );
        }

        return [];
    }

    /** @param resource $fh */
    private function writePostgresDump($fh): void
    {
        DB::connection()->disableQueryLog();

        fwrite($fh, "SET client_encoding = 'UTF8';\n");
        fwrite($fh, "SET standard_conforming_strings = on;\n");
        fwrite($fh, "SET session_replication_role = replica;\n\n");
        fwrite($fh, "BEGIN;\n\n");

        $tables = $this->tableNames();
        foreach (array_reverse($tables) as $table) {
            fwrite($fh, 'DROP TABLE IF EXISTS '.$this->ident($table)." CASCADE;\n");
        }
        fwrite($fh, "\n");

        $fkSql = [];
        foreach ($tables as $table) {
            [$create, $fks] = $this->postgresTableDdl($table);
            fwrite($fh, $create."\n\n");
            $fkSql = array_merge($fkSql, $fks);
        }

        foreach ($tables as $table) {
            $this->writePostgresInserts($fh, $table);
        }

        foreach ($this->postgresSequenceSetvals() as $sql) {
            fwrite($fh, $sql."\n");
        }
        if ($fkSql !== []) {
            fwrite($fh, "\n");
            foreach ($fkSql as $sql) {
                fwrite($fh, $sql."\n");
            }
        }

        fwrite($fh, "\nCOMMIT;\n");
        fwrite($fh, "SET session_replication_role = DEFAULT;\n");
    }

    /**
     * @return array{0: string, 1: list<string>}
     */
    private function postgresTableDdl(string $table): array
    {
        $qualified = $this->ident('public').'.'.$this->ident($table);
        $cols = DB::select(
            "SELECT a.attname AS name,
                    pg_catalog.format_type(a.atttypid, a.atttypmod) AS type,
                    a.attnotnull AS not_null,
                    pg_get_expr(ad.adbin, ad.adrelid) AS default_value,
                    CASE a.attidentity WHEN 'a' THEN 'ALWAYS' WHEN 'd' THEN 'BY DEFAULT' ELSE '' END AS identity,
                    CASE a.attgenerated WHEN 's' THEN 'STORED' ELSE '' END AS generated
             FROM pg_attribute a
             LEFT JOIN pg_attrdef ad ON ad.adrelid = a.attrelid AND ad.adnum = a.attnum
             WHERE a.attrelid = {$this->sqlString($table)}::regclass
               AND a.attnum > 0 AND NOT a.attisdropped
             ORDER BY a.attnum"
        );

        $colSql = [];
        foreach ($cols as $col) {
            $piece = $this->ident($col->name).' '.$col->type;
            if ($col->identity !== '') {
                $piece .= ' GENERATED '.$col->identity.' AS IDENTITY';
            } elseif ($col->generated !== '') {
                $piece .= ' GENERATED ALWAYS AS ('.$col->default_value.') '.$col->generated;
            } elseif ($col->default_value !== null && $col->default_value !== '') {
                $piece .= ' DEFAULT '.$col->default_value;
            }
            if ($col->not_null) {
                $piece .= ' NOT NULL';
            }
            $colSql[] = '    '.$piece;
        }

        $constraints = DB::select(
            "SELECT conname, contype, pg_get_constraintdef(oid, true) AS def
             FROM pg_constraint
             WHERE conrelid = {$this->sqlString($table)}::regclass
               AND conparentid = 0
             ORDER BY CASE contype WHEN 'p' THEN 1 WHEN 'u' THEN 2 WHEN 'c' THEN 3 WHEN 'f' THEN 4 ELSE 5 END, conname"
        );

        $fkSql = [];
        $inline = [];
        $constraintNames = [];
        foreach ($constraints as $c) {
            $constraintNames[] = $c->conname;
            $def = 'CONSTRAINT '.$this->ident($c->conname).' '.$c->def;
            if ($c->contype === 'f') {
                $fkSql[] = 'ALTER TABLE ONLY '.$qualified.' ADD '.$def.';';
            } else {
                $inline[] = '    '.$def;
            }
        }

        $sql = 'CREATE TABLE '.$qualified." (\n".implode(",\n", array_merge($colSql, $inline))."\n);";

        $indexes = DB::select(
            "SELECT indexname, indexdef
             FROM pg_indexes
             WHERE schemaname = 'public' AND tablename = ?
             ORDER BY indexname",
            [$table]
        );
        foreach ($indexes as $idx) {
            if (in_array($idx->indexname, $constraintNames, true)) {
                continue;
            }
            $sql .= "\n".$idx->indexdef.';';
        }

        return [$sql, $fkSql];
    }

    /** @param resource $fh */
    private function writePostgresInserts($fh, string $table): void
    {
        $cols = DB::select(
            "SELECT a.attname AS name, t.typname AS typname
             FROM pg_attribute a
             JOIN pg_type t ON t.oid = a.atttypid
             WHERE a.attrelid = {$this->sqlString($table)}::regclass
               AND a.attnum > 0 AND NOT a.attisdropped
             ORDER BY a.attnum"
        );
        if ($cols === []) {
            return;
        }

        $colNames = array_map(fn ($c) => $c->name, $cols);
        $types = [];
        foreach ($cols as $c) {
            $types[$c->name] = $c->typname;
        }

        $pk = DB::select(
            "SELECT a.attname AS name
             FROM pg_index i
             JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = ANY (i.indkey)
             WHERE i.indrelid = {$this->sqlString($table)}::regclass AND i.indisprimary
             ORDER BY array_position(i.indkey, a.attnum)"
        );
        $order = $pk !== []
            ? implode(', ', array_map(fn ($c) => $this->ident($c->name), $pk))
            : 'ctid';

        $quotedCols = implode(', ', array_map(fn ($n) => $this->ident($n), $colNames));
        $limit = 200;
        $after = null;
        $writtenHeader = false;
        $batch = 0;

        while (true) {
            if ($pk !== [] && $after !== null) {
                $predicates = [];
                $bindings = [];
                // Seek pages with a simple tuple comparison on the primary key.
                $parts = [];
                for ($i = 0; $i < count($pk); $i++) {
                    $and = [];
                    for ($j = 0; $j < $i; $j++) {
                        $and[] = $this->ident($pk[$j]->name).' = ?';
                        $bindings[] = $after[$pk[$j]->name];
                    }
                    $and[] = $this->ident($pk[$i]->name).' > ?';
                    $bindings[] = $after[$pk[$i]->name];
                    $parts[] = '('.implode(' AND ', $and).')';
                }
                $sql = 'SELECT '.$quotedCols.' FROM '.$this->ident($table).' WHERE '.implode(' OR ', $parts).' ORDER BY '.$order.' LIMIT '.$limit;
                $rows = json_decode(json_encode(DB::select($sql, $bindings)), true);
            } else {
                $sql = 'SELECT '.$quotedCols.' FROM '.$this->ident($table).' ORDER BY '.$order.' LIMIT '.$limit;
                if ($after !== null) {
                    // No PK: page with OFFSET via ctid of last row is awkward; use OFFSET.
                    $sql = 'SELECT '.$quotedCols.' FROM '.$this->ident($table).' ORDER BY '.$order.' LIMIT '.$limit.' OFFSET '.$batch;
                }
                $rows = json_decode(json_encode(DB::select($sql)), true);
            }

            if (! is_array($rows) || $rows === []) {
                break;
            }

            if (! $writtenHeader) {
                fwrite($fh, 'INSERT INTO '.$this->ident($table).' ('.$quotedCols.") VALUES\n");
                $writtenHeader = true;
            } else {
                // Close previous batch and start a new INSERT (safer than huge statements).
                fwrite($fh, ";\nINSERT INTO ".$this->ident($table).' ('.$quotedCols.") VALUES\n");
            }

            $line = [];
            foreach ($rows as $row) {
                $vals = [];
                foreach ($colNames as $name) {
                    $vals[] = $this->postgresLiteral($row[$name] ?? null, $types[$name]);
                }
                $line[] = '('.implode(', ', $vals).')';
            }
            fwrite($fh, implode(",\n", $line));
            $after = end($rows);
            $batch += count($rows);
            if (count($rows) < $limit) {
                break;
            }
        }

        if ($writtenHeader) {
            fwrite($fh, ";\n\n");
        }
    }

    private function postgresLiteral(mixed $value, string $typname): string
    {
        if ($value === null) {
            return 'NULL';
        }

        $typname = ltrim($typname, '_');
        if (in_array($typname, ['bool', 'boolean'], true)) {
            if (is_bool($value)) {
                return $value ? 'TRUE' : 'FALSE';
            }
            $s = strtolower((string) $value);

            return in_array($s, ['1', 't', 'true', 'yes', 'on'], true) ? 'TRUE' : 'FALSE';
        }
        if ($typname === 'bytea') {
            $bin = is_resource($value) ? stream_get_contents($value) : (string) $value;
            if (is_string($bin) && str_starts_with($bin, '\\x')) {
                return "'".$bin."'::bytea";
            }

            return "'\\x".bin2hex($bin)."'::bytea";
        }
        if (in_array($typname, ['json', 'jsonb'], true)) {
            $json = is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return $this->sqlString($json).'::'.$typname;
        }

        if (is_bool($value)) {
            return $value ? 'TRUE' : 'FALSE';
        }
        if (is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) && in_array($typname, ['int2', 'int4', 'int8', 'oid', 'int8', 'serial', 'bigserial', 'smallint', 'integer', 'bigint'], true))) {
            return (string) $value;
        }
        if (is_float($value) || (is_numeric($value) && in_array($typname, ['float4', 'float8', 'numeric', 'money'], true))) {
            return (string) $value;
        }

        return $this->sqlString((string) $value);
    }

    /**
     * @return list<string>
     */
    private function postgresSequenceSetvals(): array
    {
        $seqs = DB::select(
            "SELECT schemaname, sequencename, last_value, is_called
             FROM pg_sequences
             WHERE schemaname = 'public'
             ORDER BY sequencename"
        );
        $sql = [];
        foreach ($seqs as $s) {
            $name = $this->ident($s->schemaname).'.'.$this->ident($s->sequencename);
            $called = $s->is_called ? 'true' : 'false';
            $sql[] = 'SELECT pg_catalog.setval('.$this->sqlString($s->schemaname.'.'.$s->sequencename).', '.(int) $s->last_value.', '.$called.');';
            unset($name);
        }

        return $sql;
    }

    /** @param resource $fh */
    private function writeGenericDump($fh): void
    {
        $driver = DB::getDriverName();
        fwrite($fh, "-- Driver: {$driver}\n");
        fwrite($fh, "SET FOREIGN_KEY_CHECKS=0;\n\n");

        foreach ($this->tableNames() as $table) {
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $create = DB::select('SHOW CREATE TABLE '.$this->ident($table));
                $ddl = $create[0]->{'Create Table'} ?? $create[0]->{'Create View'} ?? null;
                if (is_string($ddl)) {
                    fwrite($fh, 'DROP TABLE IF EXISTS '.$this->ident($table).";\n");
                    fwrite($fh, $ddl.";\n\n");
                }
            }

            $columns = $this->genericColumns($table);
            if ($columns === []) {
                continue;
            }
            $quoted = implode(', ', array_map(fn ($c) => $this->ident($c), $columns));
            $offset = 0;
            $limit = 200;
            $any = false;
            while (true) {
                $rows = json_decode(json_encode(DB::select(
                    'SELECT '.$quoted.' FROM '.$this->ident($table).' LIMIT '.$limit.' OFFSET '.$offset
                )), true);
                if (! is_array($rows) || $rows === []) {
                    break;
                }
                if (! $any) {
                    fwrite($fh, 'INSERT INTO '.$this->ident($table).' ('.$quoted.") VALUES\n");
                    $any = true;
                } else {
                    fwrite($fh, ";\nINSERT INTO ".$this->ident($table).' ('.$quoted.") VALUES\n");
                }
                $lines = [];
                foreach ($rows as $row) {
                    $vals = [];
                    foreach ($columns as $col) {
                        $vals[] = $this->genericLiteral($row[$col] ?? null);
                    }
                    $lines[] = '('.implode(', ', $vals).')';
                }
                fwrite($fh, implode(",\n", $lines));
                $offset += count($rows);
                if (count($rows) < $limit) {
                    break;
                }
            }
            if ($any) {
                fwrite($fh, ";\n\n");
            }
        }

        fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
    }

    /**
     * @return list<string>
     */
    private function genericColumns(string $table): array
    {
        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            return array_map(
                fn ($r) => $r->Field,
                DB::select('SHOW COLUMNS FROM '.$this->ident($table))
            );
        }
        if ($driver === 'sqlite') {
            return array_map(
                fn ($r) => $r->name,
                DB::select('PRAGMA table_info('.$this->ident($table).')')
            );
        }

        return [];
    }

    private function genericLiteral(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return $this->sqlString((string) $value);
    }

    private function ident(string $name): string
    {
        if (DB::getDriverName() === 'pgsql') {
            return '"'.str_replace('"', '""', $name).'"';
        }
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return '`'.str_replace('`', '``', $name).'`';
        }

        return '"'.str_replace('"', '""', $name).'"';
    }

    private function sqlString(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }

    private function oneLine(string $value): string
    {
        return trim(preg_replace('/\s+/', ' ', $value) ?? $value);
    }
}
