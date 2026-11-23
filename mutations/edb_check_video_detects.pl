# EDB_CHECK_VIDEO_DETECTS: the browser's check detects this node's ffprobe in the web request again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (!ffprobe_status::site_has_ffprobe_recorded()) {~;
    $to = q~        if (!ffprobe_status::site_has_ffprobe()) {~;
}
s/\Q$from\E/$to/;
