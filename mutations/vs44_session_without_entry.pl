# VS44_session_without_entry.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$activity = self::require_playback($cmid);~;
    $to = q~$activity = self::answer(get_coursemodule_from_id('interactivevideo', $cmid), \context_module::instance($cmid));~;
}
s/\Q$from\E/$to/;
