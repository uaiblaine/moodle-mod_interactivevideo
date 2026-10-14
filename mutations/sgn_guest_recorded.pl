# SGN_guest_recorded: record_graded_completion records a guest's completion.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if ($userid <= 1 || isguestuser($userid)) {
            throw new \coding_exception('record_graded_completion() records a real user\'s completion');
        }
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
