# RK_no_grade_after_commit: Write no grade, outcome or completion after a merge or a repair.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        $record = learner_results::derive(~;
    $to = q~        $record = (fn() => (object) ['progress' => null])(~;
}
s/\Q$from\E/$to/;
