# bs10_add_skips_rule: Create an activity without asking the upload rule.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~    // A video of the site's Bunny Stream library: decided and recorded in local_bunnystream before the write.
    \\mod_interactivevideo\\local\\bunnystream::require_video_allowed($moduleinstance, (int) $USER->id);~;
    $to = q~~;
}
s/\Q$from\E/$to/;
