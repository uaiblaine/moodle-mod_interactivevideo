# S406_edit_not_asked.
BEGIN {
    $from = q~        if ($cmid > 0) {
            $cm = get_coursemodule_from_id('interactivevideo', $cmid);~;
    $to = q~        if (false) {
            $cm = get_coursemodule_from_id('interactivevideo', $cmid);~;
}
s/\Q$from\E/$to/;
