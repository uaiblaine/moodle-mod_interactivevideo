# ECH_NO_MARKER: nothing is recorded before ffprobe runs, so a reader that dies leaves no evidence.
BEGIN {
    $from = q~            $marker = $this->write_manifest($contenthash, self::STATUS_ERROR, array_values($kept));~;
    $to = q~            $marker = ['version' => self::MANIFEST_VERSION, 'status' => self::STATUS_ERROR, 'time' => self::now(), 'tracks' => []];~;
}
s/\Q$from\E/$to/;
