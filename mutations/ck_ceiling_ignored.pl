# CK_CEILING_IGNORED: the administrator's ceiling does not bound a chunk.
BEGIN {
    $from = q~        $ceiling = upload_settings::max_chunk_bytes();~;
    $to = q~        $ceiling = self::MAX_CHUNK_BYTES;~;
}
s/\Q$from\E/$to/;
