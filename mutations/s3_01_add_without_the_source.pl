# s3_01_add_without_the_source.
BEGIN {
    $from = q~\\mod_interactivevideo\\local\\videosource\\dispatch::before_save($moduleinstance, (int) $USER->id, true);~;
    $to = q~~;
}
s/\Q$from\E/$to/;
