# SGX_replace_keeps_the_floor: A replacing record cannot lower the stored XP total.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            if ($replace) {
                // A grader's retake replaces this interaction's XP, so only the rest of the total is protected.
                $storedxp = max(0.0, $storedxp - $previousxp);
            }
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
