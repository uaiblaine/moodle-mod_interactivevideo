# S410_editor_not_staff.
BEGIN {
    $from = q~if (!coursestaff::is_staff($context, 'mod/interactivevideo:edit')) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
