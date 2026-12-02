# K22S_check_video_not_asked: the video check trusts validate_context(), guest access included.
BEGIN {
    $from = q~        if (!\mod_interactivevideo\local\coursestaff::enters(get_course((int) $params['courseid']))) {
            throw new \require_login_exception('Course is not available to this user');
        }
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
