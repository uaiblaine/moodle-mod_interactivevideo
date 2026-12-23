# LR02_no_lock: what follows a learner's progress is written under no lock.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            ->get_lock(self::lock_key($modname, $instanceid, $userid), $timeout);~;
    $to = q~            ->get_lock('other', $timeout);~;
}
s/\Q$from\E/$to/;
