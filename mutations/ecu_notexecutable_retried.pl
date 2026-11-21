# ECU_NOTEXECUTABLE_RETRIED: a binary that may not be executed is not the documented absence, so the upload never passes.
BEGIN {
    $from = q~        return $status === self::MISSING || $status === self::NOT_EXECUTABLE;~;
    $to = q~        return $status === self::MISSING;~;
}
s/\Q$from\E/$to/;
