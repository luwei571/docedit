<?php
/**
 * 极简 OLE 复合文档（CFB）读取器，仅用于旧版 Word / PowerPoint 的纯文本抽取。
 * 支持 512 字节头的 v3/v4 文件、FAT/DIFAT、MiniFAT 与目录流；不做写入。
 */

function ole_u16(string $data, int $off): int
{
    return unpack('v', substr($data, $off, 2))[1] ?? 0;
}

function ole_u32(string $data, int $off): int
{
    return unpack('V', substr($data, $off, 4))[1] ?? 0;
}

function ole_read_at(string $file, int $off, int $len): string
{
    if ($len <= 0) return '';
    $fp = fopen($file, 'rb');
    if (!$fp) throw new RuntimeException('无法打开 OLE 文件');
    fseek($fp, $off);
    $data = fread($fp, $len);
    fclose($fp);
    return $data === false ? '' : $data;
}

/**
 * 读取 OLE 文件里的所有流。
 * @return array<string,string> 流名 => 内容
 */
function ole_streams(string $path): array
{
    $size = filesize($path);
    if ($size === false || $size < 512) throw new RuntimeException('OLE 文件过小');
    $header = ole_read_at($path, 0, 512);
    if (substr($header, 0, 8) !== "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") {
        throw new RuntimeException('不是 OLE 复合文档');
    }
    $sectorShift = ole_u16($header, 0x1E);
    $miniShift = ole_u16($header, 0x20);
    if ($sectorShift < 7 || $sectorShift > 12 || $miniShift < 4 || $miniShift > 10) {
        throw new RuntimeException('OLE 扇区参数异常');
    }
    $sectorSize = 1 << $sectorShift;
    $miniSize = 1 << $miniShift;
    $numFat = ole_u32($header, 0x2C);
    $firstDir = ole_u32($header, 0x30);
    $cutoff = ole_u32($header, 0x38);
    $firstMiniFat = ole_u32($header, 0x3C);
    $numMiniFat = ole_u32($header, 0x40);
    $firstDifat = ole_u32($header, 0x44);
    $numDifat = ole_u32($header, 0x48);

    $sectorOffset = static fn(int $sector): int => 512 + $sector * $sectorSize;
    $readSector = static function (int $sector) use ($path, $sectorOffset, $sectorSize): string {
        return ole_read_at($path, $sectorOffset($sector), $sectorSize);
    };

    $difat = [];
    for ($i = 0; $i < 109; $i++) {
        $v = ole_u32($header, 0x4C + $i * 4);
        if ($v < 0xFFFFFFFA) $difat[] = $v;
    }
    $seen = [];
    $next = $firstDifat;
    for ($i = 0; $i < $numDifat && $next < 0xFFFFFFFA && !isset($seen[$next]); $i++) {
        $seen[$next] = true;
        $sec = $readSector($next);
        $per = intdiv($sectorSize, 4) - 1;
        for ($j = 0; $j < $per; $j++) {
            $v = ole_u32($sec, $j * 4);
            if ($v < 0xFFFFFFFA) $difat[] = $v;
        }
        $next = ole_u32($sec, $sectorSize - 4);
    }

    $fat = [];
    foreach (array_slice($difat, 0, $numFat) as $fatSector) {
        $sec = $readSector((int)$fatSector);
        $count = intdiv(strlen($sec), 4);
        for ($i = 0; $i < $count; $i++) {
            $fat[] = ole_u32($sec, $i * 4);
        }
    }
    if (!$fat) throw new RuntimeException('OLE FAT 为空');

    $chain = static function (int $start, array $table, int $max = 1000000): array {
        $out = [];
        $seen = [];
        $cur = $start;
        while ($cur < 0xFFFFFFFA && count($out) < $max && !isset($seen[$cur])) {
            $seen[$cur] = true;
            $out[] = $cur;
            $cur = (int)($table[$cur] ?? 0xFFFFFFFE);
            if ($cur === 0) break;
        }
        return $out;
    };

    $dirData = '';
    foreach ($chain($firstDir, $fat) as $sector) {
        $dirData .= $readSector($sector);
    }
    if ($dirData === '') throw new RuntimeException('OLE 目录为空');

    $entries = [];
    $root = null;
    $entryCount = intdiv(strlen($dirData), 128);
    for ($i = 0; $i < $entryCount; $i++) {
        $e = substr($dirData, $i * 128, 128);
        $type = ord($e[66]);
        if ($type === 0) continue;
        $name = trim(iconv('UTF-16LE', 'UTF-8', substr($e, 0, 64)), "\0");
        $start = ole_u32($e, 116);
        $streamSize = ole_u32($e, 120);
        $entry = ['name' => $name, 'type' => $type, 'start' => $start, 'size' => $streamSize];
        $entries[] = $entry;
        if ($type === 5) $root = $entry;
    }

    $miniStream = '';
    if ($root && $root['size'] > 0) {
        foreach ($chain((int)$root['start'], $fat) as $sector) {
            $miniStream .= $readSector($sector);
        }
        if (strlen($miniStream) > $root['size']) {
            $miniStream = substr($miniStream, 0, $root['size']);
        }
    }

    $miniFat = [];
    if ($firstMiniFat < 0xFFFFFFFA && $numMiniFat > 0) {
        foreach ($chain($firstMiniFat, $fat) as $sector) {
            $sec = $readSector($sector);
            $count = intdiv(strlen($sec), 4);
            for ($i = 0; $i < $count; $i++) $miniFat[] = ole_u32($sec, $i * 4);
        }
    }

    $streams = [];
    foreach ($entries as $entry) {
        if ($entry['type'] !== 2 || $entry['size'] <= 0) continue;
        $start = (int)$entry['start'];
        $streamSize = (int)$entry['size'];
        $data = '';
        if ($streamSize < $cutoff) {
            if ($miniStream === '') continue;
            $cur = $start;
            $seenMini = [];
            $need = $streamSize;
            while ($need > 0 && $cur < 0xFFFFFFFA && !isset($seenMini[$cur])) {
                $seenMini[$cur] = true;
                $off = $cur * $miniSize;
                $chunk = substr($miniStream, $off, min($miniSize, $need));
                if ($chunk === '') break;
                $data .= $chunk;
                $need -= strlen($chunk);
                $cur = (int)($miniFat[$cur] ?? 0xFFFFFFFE);
            }
        } else {
            foreach ($chain($start, $fat) as $sector) {
                $data .= $readSector($sector);
                if (strlen($data) >= $streamSize) break;
            }
        }
        if (strlen($data) > $streamSize) $data = substr($data, 0, $streamSize);
        $streams[$entry['name']] = $data;
    }
    return $streams;
}
