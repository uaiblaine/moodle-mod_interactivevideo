# be01_ungranted_stored_plays: Play a stored video the activity's course was not given.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            } else if (!self::is_granted($guid, (int) $cm->course)) {~;
    $to = q~            } else if (false) {~;
}
s/\Q$from\E/$to/;
