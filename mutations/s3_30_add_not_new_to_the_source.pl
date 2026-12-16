# S330_add_not_new_to_the_source.
BEGIN {
    $from = q~\\mod_interactivevideo\\local\\videosource\\dispatch::before_save($moduleinstance, (int) $USER->id, true);~;
    $to = q~\\mod_interactivevideo\\local\\videosource\\dispatch::before_save($moduleinstance, (int) $USER->id);~;
}
s/\Q$from\E/$to/;
