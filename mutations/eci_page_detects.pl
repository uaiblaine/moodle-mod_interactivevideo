# ECI_PAGE_DETECTS: the player's tracks run this node's ffprobe detection in the page request.
BEGIN {
    $from = q~            if (ffprobe_status::site_has_ffprobe_recorded()) {~;
    $to = q~            if (ffprobe_status::site_has_ffprobe()) {~;
}
s/\Q$from\E/$to/;
