# ECM_FAILED_BINARY_PASSED: a binary that failed its version check takes the unchecked pass, so a single node lets
# every upload past a required rule while the failed answer stands.
BEGIN {
    $from = q~        if (ffprobe_status::is_absence($status) && !ffprobe_status::site_has_ffprobe()) {~;
    $to = q~        if (!ffprobe_status::site_has_ffprobe()) {~;
}
s/\Q$from\E/$to/;
