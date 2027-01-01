# K22F_list_bare_capability: get_cm_by_courseid reads the course capability with no course entry.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        \\mod_interactivevideo\\local\\course_entry::require_capability($courseid, 'mod/interactivevideo:edit');
~;
    $to = q~        $coursecontext = context_course::instance($courseid, MUST_EXIST);
        require_capability('mod/interactivevideo:edit', $coursecontext);
~;
}
s/\Q$from\E/$to/;
