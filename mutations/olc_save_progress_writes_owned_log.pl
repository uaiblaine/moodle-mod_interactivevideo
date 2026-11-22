# olc_save_progress_writes_owned_log: A browser save_progress writes and deletes the log rows of a type that owns them.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            !self::is_log_owned_type($storedtype)~;
    $to = q~            true~;
}
s/\Q$from\E/$to/;
