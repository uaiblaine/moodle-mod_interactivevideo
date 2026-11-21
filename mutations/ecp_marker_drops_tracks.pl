# ECP_MARKER_DROPS_TRACKS: the marker lists none of the tracks an earlier read wrote, so a read that dies or fails hides them.
BEGIN {
    $from = q~            $marker = $this->write_manifest($contenthash, self::STATUS_ERROR, array_values($kept));~;
    $to = q~            $marker = $this->write_manifest($contenthash, self::STATUS_ERROR, []);~;
}
s/\Q$from\E/$to/;
