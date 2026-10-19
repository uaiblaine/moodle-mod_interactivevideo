# XP_headers_unescaped: a header carries a formula.
BEGIN {
    $from = q~return array_map(fn($header) => \core\dataformat::escape_spreadsheet_formula($header), $columns);~;
    $to = q~return $columns;~;
}
s/\Q$from\E/$to/;
