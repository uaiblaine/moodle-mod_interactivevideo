# VS05_missing_id_told_apart: an id of nothing answers differently from a closed activity.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~may not enter is.
            throw new \require_login_exception('Activity is not available');~;
    $to = q~may not enter is.
            throw new \moodle_exception('invalidrecord');~;
}
s/\Q$from\E/$to/;
