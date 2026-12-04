# ST13_picker_preview_capability_only: The content bank preview asks the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        \\mod_interactivevideo\\local\\coursestaff::require_staff(
            \\context::instance_by_id((int) $content->get_contextid()),
            'moodle/contentbank:access'
        );
~;
    $to = q~        require_capability('moodle/contentbank:access', \\context::instance_by_id((int) $content->get_contextid()));
~;
}
s/\Q$from\E/$to/;
