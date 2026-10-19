# RTE_chunk_size_zero: a chunk size below 1 is accepted.
BEGIN {
    $from = q~if ($params['chunksize'] < 1) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
