# WA03_stored_video_ignored.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!activity::stores_video($stored, (string) $session->guid)) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
