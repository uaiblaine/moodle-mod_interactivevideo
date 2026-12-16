# S332_add_not_new_to_the_old_path.
BEGIN {
    $from = q~\\mod_interactivevideo\\local\\bunnystream::require_video_allowed($moduleinstance, (int) $USER->id, true);~;
    $to = q~\\mod_interactivevideo\\local\\bunnystream::require_video_allowed($moduleinstance, (int) $USER->id);~;
}
s/\Q$from\E/$to/;
