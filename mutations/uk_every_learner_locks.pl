# UK_every_learner_locks: Every learner of a window takes the lock and is re-read, needed or not.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                    if (!$evidence['missing']) {
                        continue;
                    }~;
    $to = q~                    if (false) {
                        continue;
                    }~;
}
s/\Q$from\E/$to/;
