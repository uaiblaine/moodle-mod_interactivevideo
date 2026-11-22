# ECN_NAME_OVERFLOWS: a replaced extension can take the stored name past 255 characters.
BEGIN {
    $from = q~        return \core_text::substr($base, 0, $room) . '.' . $extensions[0];~;
    $to = q~        return $base . '.' . $extensions[0];~;
}
s/\Q$from\E/$to/;
