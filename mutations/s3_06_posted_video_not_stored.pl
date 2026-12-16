# S306_posted_video_not_stored.
BEGIN {
    $from = q~\mod_interactivevideo\local\videosource\dispatch::store_posted($data);~;
    $to = q~~;
}
s/\Q$from\E/$to/;
