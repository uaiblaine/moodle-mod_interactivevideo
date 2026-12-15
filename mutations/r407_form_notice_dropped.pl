# r407_form_notice_dropped: Never print the notice in the activity form.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if ($unavailable !== null) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
