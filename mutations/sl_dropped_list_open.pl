# SL_dropped_list_open: a dropped list is taken from whoever core's drop script let in.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~    \\mod_interactivevideo\\local\\coursestaff::require_staff(
        context_course::instance((int) $uploadinfo->course->id),
        'mod/interactivevideo:addinstance'
    );
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
