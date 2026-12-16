# RTD_chunk_uncapped: The export chunk service returns as many rows as asked.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~min((int) $params['chunksize'], report_export::CHUNK_SIZE)~;
    $to = q~(int) $params['chunksize']~;
}
s/\Q$from\E/$to/;
