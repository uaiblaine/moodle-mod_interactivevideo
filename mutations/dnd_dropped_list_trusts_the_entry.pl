# DND_dropped_list_trusts_the_entry: A list of videos dropped on the course is read for a lapsed teacher.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~    \mod_interactivevideo\local\coursestaff::require_staff(
        context_course::instance((int) $uploadinfo->course->id),
        'mod/interactivevideo:addinstance'
    );
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
