# K22S_chunk_can_access: the chunk route asks can_access_course() again.
BEGIN {
    $from = q~        return \mod_interactivevideo\local\coursestaff::enters($course);~;
    $to = q~        return is_siteadmin() || can_access_course($course, null, '', true);~;
}
s/\Q$from\E/$to/;
