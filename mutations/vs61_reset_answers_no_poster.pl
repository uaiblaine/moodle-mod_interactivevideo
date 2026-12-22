# VS61_reset_answers_no_poster: a reset answers no poster for an activity without a stored one.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if ($fromform->resetappearance && empty($cmdata->posterimage)) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
