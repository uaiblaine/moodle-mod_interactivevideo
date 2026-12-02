# K22S_panel_not_asked: the upload panel is drawn for a lapsed teacher let in as a guest.
BEGIN {
    $from = q~    if (!\mod_interactivevideo\local\coursestaff::enters(get_course((int) $coursecontext->instanceid))) {
        throw new require_login_exception('Course is not available to this user');
    }
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
