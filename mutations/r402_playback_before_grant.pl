# r402_playback_before_grant: Skip the grant for a viewer of the activity's own video, so an ungranted viewer reads what Bunny answered.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~} else if (!self::is_granted($guid, (int) $cm->course)) {~;
    $to = q~} else if (false) {~;
}
s/\Q$from\E/$to/;
