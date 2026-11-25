# FS_FAILED_BINARY_ENDS_TASK: a binary that failed its version check ends the tasks as if the site had no ffprobe.
BEGIN {
    $from = q~        if (!self::is_absence($own['status']) || self::site_has_ffprobe()) {~;
    $to = q~        if (self::site_has_ffprobe()) {~;
}
s/\Q$from\E/$to/;
