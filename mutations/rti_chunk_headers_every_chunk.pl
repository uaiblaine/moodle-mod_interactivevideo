# RTI_chunk_headers_every_chunk: every chunk carries the header row.
BEGIN {
    $from = q~'columns' => $first ? array_values($this->get_columns()) : [],~;
    $to = q~'columns' => array_values($this->get_columns()),~;
}
s/\Q$from\E/$to/;
