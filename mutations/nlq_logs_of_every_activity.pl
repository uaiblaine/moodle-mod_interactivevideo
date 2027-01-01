# NLQ_logs_of_every_activity: A read by learner alone crosses activities.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$conditions = ["userid $insql", 'cmid = :cmid'];~;
    $to = q~$conditions = ["userid $insql", '0 <> :cmid'];~;
}
s/\Q$from\E/$to/;
