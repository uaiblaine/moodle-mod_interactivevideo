# LR06_no_grade: no grade is written from a learner's progress.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                $progress
                    ? report_helper::gradable_xp((float) $progress->xp, $details, $completed, $inputs['items'])
                    : 0.0,~;
    $to = q~                0.0,~;
}
s/\Q$from\E/$to/;
