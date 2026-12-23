# UP06_first_failure_ends_the_task: one failing learner costs the rest theirs.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                $failure = $e;
            }~;
    $to = q~                throw $e;
            }~;
}
s/\Q$from\E/$to/;
