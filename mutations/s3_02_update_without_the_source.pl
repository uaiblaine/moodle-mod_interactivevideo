# s3_02_update_without_the_source.
BEGIN {
    $from = q~\\mod_interactivevideo\\local\\videosource\\dispatch::before_save($moduleinstance, (int) $USER->id);~;
    $to = q~~;
}
s/\Q$from\E/$to/;
