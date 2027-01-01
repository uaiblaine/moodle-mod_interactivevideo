# NMF_every_learner_forgotten: Taking some learners off takes every learner of the activity.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~($users === null || isset($users[$userid]))~;
    $to = q~true~;
}
s/\Q$from\E/$to/;
