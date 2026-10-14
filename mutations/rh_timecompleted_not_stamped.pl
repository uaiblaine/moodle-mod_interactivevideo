# RH_timecompleted_not_stamped: Leave no completion instant when the union meets the threshold.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                $timecompleted = time();
            }~;
    $to = q~            }~;
}
s/\Q$from\E/$to/;
