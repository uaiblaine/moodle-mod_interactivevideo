# RTD_chunk_uncapped: a chunk is as large as the caller asks.
BEGIN {
    $from = q~min($params['chunksize'], report_export::CHUNK_SIZE)~;
    $to = q~$params['chunksize']~;
}
s/\Q$from\E/$to/;
