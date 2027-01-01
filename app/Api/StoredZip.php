<?php

namespace App\Api;

/** Minimal zip writer (stored, no compression), so exports do not need the zip PHP extension. */
final class StoredZip
{
    private $fh;
    private array $central = [];
    private int $offset = 0;

    public function __construct(string $path)
    {
        $this->fh = fopen($path, 'wb');
    }

    public function add(string $name, string $data): void
    {
        $crc = crc32($data);
        $len = strlen($data);
        [$time, $date] = self::dosTime();
        $header = pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, $time, $date, $crc, $len, $len, strlen($name), 0) . $name;
        fwrite($this->fh, $header . $data);
        $this->central[] = pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, 0, $time, $date, $crc, $len, $len, strlen($name), 0, 0, 0, 0, 0, $this->offset) . $name;
        $this->offset += strlen($header) + $len;
    }

    public function close(): void
    {
        $cd = implode('', $this->central);
        fwrite($this->fh, $cd . pack('VvvvvVVv', 0x06054b50, 0, 0, count($this->central), count($this->central), strlen($cd), $this->offset, 0));
        fclose($this->fh);
    }

    private static function dosTime(): array
    {
        $t = getdate();

        return [($t['hours'] << 11) | ($t['minutes'] << 5) | intdiv($t['seconds'], 2), (($t['year'] - 1980) << 9) | ($t['mon'] << 4) | $t['mday']];
    }
}
