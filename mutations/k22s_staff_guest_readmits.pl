# K22S_staff_guest_readmits: the earlier draft, can_access_course() for the staff half (guest access readmits).
BEGIN {
    $from = q~        return is_viewing($context) || is_enrolled($context, null, '', true);~;
    $to = q~        return can_access_course($course, null, '', true);~;
}
s/\Q$from\E/$to/;
