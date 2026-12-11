<?php
declare(strict_types=1);

/** Escape untrusted text before fputcsv; trusted native numeric values remain numeric. */
final class CsvHelper
{
    public static function cell(mixed $value): mixed
    {
        if (!is_string($value) || $value==='') return $value;
        // Spreadsheet programs can ignore leading whitespace/control characters before a formula.
        if (preg_match('/^[\s\x00-\x1f\x7f\x{FEFF}]*[=+@\-]/u',$value)===1 || preg_match('/^[\t\r\n]/',$value)===1) return "'".$value;
        return $value;
    }

    /** Keep separator and quoting compatible with existing exports. */
    public static function write($stream,array $row,string $separator=','): int|false
    {
        return fputcsv($stream,array_map([self::class,'cell'],$row),$separator,'"','');
    }
}
