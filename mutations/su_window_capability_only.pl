# SU_window_capability_only: the playback window is moved by the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (\\mod_interactivevideo\\local\\coursestaff::is_staff($context, 'mod/interactivevideo:edit')) {~;
    $to = q~        if (has_capability('mod/interactivevideo:edit', $context)) {~;
}
s/\Q$from\E/$to/;
