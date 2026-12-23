# LR09_pass_without_lock: a rating pass writes under no lock.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            learner_results::serialise($modname, $instanceid, $userid, function () use (~;
    $to = q~            learner_results::serialise($modname, 0, $userid, function () use (~;
}
s/\Q$from\E/$to/;
