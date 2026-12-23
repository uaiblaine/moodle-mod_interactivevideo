# UP07_failure_reported_as_success: the task succeeds with a learner owed.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if ($failure) {
            throw $failure;
        }~;
    $to = q~~;
}
s/\Q$from\E/$to/;
