# VM_state_learner_deadline_ignored: The state pass checks the deadline only between windows.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                if (($sweep->late)()) {
                    return self::cursor_before($window, $firstrow, $cursor);
                }
                $handled[$key] = true;
                $summary['stalestate']++;~;
    $to = q~                $handled[$key] = true;
                $summary['stalestate']++;~;
}
s/\Q$from\E/$to/;
