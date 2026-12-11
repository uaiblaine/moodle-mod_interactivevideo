# bs11_update_skips_rule: Update an activity without asking the upload rule.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~    }
    \\mod_interactivevideo\\local\\bunnystream::require_video_allowed($moduleinstance, (int) $USER->id);
    // The previous grade maximum~;
    $to = q~    }
    // The previous grade maximum~;
}
s/\Q$from\E/$to/;
