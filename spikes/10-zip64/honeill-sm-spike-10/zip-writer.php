<?php
// Throwaway streaming ZIP writer for spike 10 (ADR 0008). Works across many short requests: every step
// starts by truncating the archive to the last committed offset, so a request that dies mid-write leaves
// nothing behind that the next step keeps.

defined('ABSPATH') || exit;

final class Honeill_SM_Spike10_Zip
{
    private const STORE_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'mp4', 'mov', 'webm', 'mp3', 'm4a', 'zip', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar', 'woff', 'woff2', 'pdf'];
    private const STORE_OVER = 64 * 1048576;
    private const READ = 8 * 1048576;

    private $fh;
    private $cd;
    private array $s;

    public function __construct(private string $path, private string $state_path)
    {
        $this->s = is_readable($state_path) ? json_decode(file_get_contents($state_path), true) : [];
    }

    public static function start(string $path, string $state_path, array $items): self
    {
        @unlink($path);
        file_put_contents($path, '');
        file_put_contents($state_path . '.cd', '');
        file_put_contents($state_path . '.items', implode("\n", array_map('json_encode', $items)) . "\n");
        file_put_contents($state_path, json_encode(['offset' => 0, 'cd_len' => 0, 'entries' => 0, 'next' => 0, 'items' => count($items), 'current' => null, 'done' => false]));
        return new self($path, $state_path);
    }

    private ?SplFileObject $items = null;

    private function item(int $i): array
    {
        $this->items ??= new SplFileObject($this->state_path . '.items');
        $this->items->seek($i);
        return json_decode(trim($this->items->current()), true);
    }

    public function state(): array
    {
        return $this->s;
    }

    private function commit(): void
    {
        fflush($this->fh);
        fflush($this->cd);
        $this->s['offset'] = ftell($this->fh);
        $this->s['cd_len'] = ftell($this->cd);
        file_put_contents($this->state_path . '.tmp', json_encode($this->s));
        rename($this->state_path . '.tmp', $this->state_path);
    }

    private static function dos_time(int $t): array
    {
        $d = getdate($t);
        $year = max(1980, $d['year']);
        return [($d['hours'] << 11) | ($d['minutes'] << 5) | intdiv($d['seconds'], 2), (($year - 1980) << 9) | ($d['mon'] << 5) | $d['mday']];
    }

    // Local header; entries that might pass 4 GB reserve a ZIP64 extra field, patched at the end.
    private function open_entry(string $name, int $method, bool $zip64, int $mtime): array
    {
        [$time, $date] = self::dos_time($mtime);
        $extra = $zip64 ? pack('vvPP', 0x0001, 16, 0, 0) : '';
        $at = ftell($this->fh);
        fwrite($this->fh, pack('VvvvvvVVVvv', 0x04034b50, $zip64 ? 45 : 20, 0x0800, $method, $time, $date, 0, $zip64 ? 0xFFFFFFFF : 0, $zip64 ? 0xFFFFFFFF : 0, strlen($name), strlen($extra)) . $name . $extra);
        $crc = hash_init('crc32b');
        return ['name' => $name, 'method' => $method, 'zip64' => $zip64, 'time' => $time, 'date' => $date, 'header' => $at, 'crc' => base64_encode(serialize($crc)), 'comp' => 0, 'size' => 0, 'pos' => 0, 'extra' => 0];
    }

    private function close_entry(array $e): void
    {
        $crc = hexdec(hash_final(unserialize(base64_decode($e['crc']))));
        $end = ftell($this->fh);
        fseek($this->fh, $e['header'] + 14);
        if ($e['zip64']) {
            fwrite($this->fh, pack('V', $crc));
            fseek($this->fh, $e['header'] + 30 + strlen($e['name']) + 4);
            fwrite($this->fh, pack('PP', $e['size'], $e['comp']));
        } else {
            fwrite($this->fh, pack('VVV', $crc, $e['comp'], $e['size']));
        }
        fseek($this->fh, $end);
        fwrite($this->cd, json_encode(['n' => $e['name'], 'm' => $e['method'], 't' => $e['time'], 'd' => $e['date'], 'c' => $crc, 'cs' => $e['comp'], 's' => $e['size'], 'o' => $e['header']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        $this->s['entries']++;
        $this->s['current'] = null;
    }

    private function write_data(array &$e, string $data, bool $last): void
    {
        $ctx = unserialize(base64_decode($e['crc']));
        hash_update($ctx, $data);
        $e['crc'] = base64_encode(serialize($ctx));
        $e['size'] += strlen($data);
        if (8 === $e['method']) {
            // A fresh compressor per segment, ended with a full flush (byte-aligned, no back-references), so
            // segments written in different requests join into one valid stream; only the last is final.
            $deflate = deflate_init(ZLIB_ENCODING_RAW, ['level' => 6]);
            $data = deflate_add($deflate, $data, $last ? ZLIB_FINISH : ZLIB_FULL_FLUSH);
        }
        fwrite($this->fh, $data);
        $e['comp'] += strlen($data);
    }

    // $dump yields SQL for database.sql: fn(array $cursor, float $deadline): [string $sql, ?array $next_cursor].
    public function step(float $budget, callable $dump): array
    {
        $deadline = microtime(true) + $budget;
        $this->fh = fopen($this->path, 'c+b');
        ftruncate($this->fh, $this->s['offset']);
        fseek($this->fh, $this->s['offset']);
        $this->cd = fopen($this->state_path . '.cd', 'c+b');
        ftruncate($this->cd, $this->s['cd_len']);
        fseek($this->cd, $this->s['cd_len']);
        while (!$this->s['done'] && microtime(true) < $deadline) {
            $e = $this->s['current'];
            if (null === $e) {
                if ($this->s['next'] >= $this->s['items']) {
                    $this->finish();
                    break;
                }
                $item = $this->item($this->s['next']++);
                if ('db' === $item['type']) {
                    $e = $this->open_entry('database.sql', 0, true, time()) + ['type' => 'db', 'cursor' => []];
                } else {
                    $ext = strtolower(pathinfo($item['path'], PATHINFO_EXTENSION));
                    $store = 0 === $item['size'] || in_array($ext, self::STORE_EXT, true) || $item['size'] > self::STORE_OVER;
                    $e = $this->open_entry($item['name'], $store ? 0 : 8, $item['size'] >= 0xFFFFFFFF - 1048576, $item['mtime']) + ['type' => 'file', 'path' => $item['path'], 'total' => $item['size']];
                }
            }
            if ('db' === $e['type']) {
                [$sql, $next] = $dump($e['cursor'], $deadline);
                $this->write_data($e, $sql, false);
                $e['cursor'] = $next;
                if (null === $next) {
                    $this->close_entry($e);
                    $this->commit();
                    continue;
                }
            } else {
                $in = @fopen($e['path'], 'rb');
                $done = true;
                if ($in) {
                    fseek($in, $e['pos']);
                    while (microtime(true) < $deadline) {
                        $chunk = fread($in, self::READ);
                        $chunk = false === $chunk ? '' : $chunk;
                        $e['pos'] += strlen($chunk);
                        $done = '' === $chunk || $e['pos'] >= $e['total'] || feof($in);
                        $this->write_data($e, $chunk, $done);
                        if ($done) {
                            break;
                        }
                    }
                    fclose($in);
                }
                if ($done) {
                    $this->close_entry($e);
                    $this->commit();
                    continue;
                }
            }
            $this->s['current'] = $e;
            $this->commit();
        }
        fclose($this->fh);
        fclose($this->cd);
        return $this->s;
    }

    private function finish(): void
    {
        $cd_start = ftell($this->fh);
        $count = 0;
        rewind($this->cd);
        while (false !== ($line = fgets($this->cd))) {
            $c = json_decode($line, true);
            $big = $c['s'] >= 0xFFFFFFFF || $c['cs'] >= 0xFFFFFFFF || $c['o'] >= 0xFFFFFFFF;
            $extra = '';
            if ($big) {
                $extra = pack('PPP', $c['s'], $c['cs'], $c['o']);
                $extra = pack('vv', 0x0001, strlen($extra)) . $extra;
            }
            fwrite($this->fh, pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 0x033F, $big ? 45 : 20, 0x0800, $c['m'], $c['t'], $c['d'], $c['c'], $big ? 0xFFFFFFFF : $c['cs'], $big ? 0xFFFFFFFF : $c['s'], strlen($c['n']), strlen($extra), 0, 0, 0, 0100644 << 16, $big ? 0xFFFFFFFF : $c['o']) . $c['n'] . $extra);
            $count++;
        }
        $cd_end = ftell($this->fh);
        $cd_size = $cd_end - $cd_start;
        if ($count >= 0xFFFF || $cd_start >= 0xFFFFFFFF || $cd_size >= 0xFFFFFFFF) {
            fwrite($this->fh, pack('VPvvVVPPPP', 0x06064b50, 44, 0x033F, 45, 0, 0, $count, $count, $cd_size, $cd_start));
            fwrite($this->fh, pack('VVPV', 0x07064b50, 0, $cd_end, 1));
            fwrite($this->fh, pack('VvvvvVVv', 0x06054b50, 0, 0, min($count, 0xFFFF), min($count, 0xFFFF), min($cd_size, 0xFFFFFFFF), min($cd_start, 0xFFFFFFFF), 0));
        } else {
            fwrite($this->fh, pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, $cd_size, $cd_start, 0));
        }
        $this->s['done'] = true;
        $this->commit();
    }
}
