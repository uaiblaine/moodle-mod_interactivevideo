# K22G_save_bare_capability: set_defaults reads the course capability with no course entry.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        \\mod_interactivevideo\\local\\course_entry::require_capability($courseid, 'mod/interactivevideo:manage');
        $defaults = required_param('defaults', PARAM_TEXT);
~;
    $to = q~        $coursecontext = context_course::instance($courseid, MUST_EXIST);
        require_capability('mod/interactivevideo:manage', $coursecontext);
        $defaults = required_param('defaults', PARAM_TEXT);
~;
}
s/\Q$from\E/$to/;
