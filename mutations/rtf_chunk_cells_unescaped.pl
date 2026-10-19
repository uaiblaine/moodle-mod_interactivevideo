# RTF_chunk_cells_unescaped: a data cell reaches the tab carrying a formula.
BEGIN {
    $from = q~(string) \core\dataformat::escape_spreadsheet_formula($cell)~;
    $to = q~(string) $cell~;
}
s/\Q$from\E/$to/;
