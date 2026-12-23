# WA11_completion_not_updated: no beat has core derive the activity's completion.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            fn() => learner_results::update_state($cm, $userid, COMPLETION_COMPLETE),~;
    $to = q~            fn() => null,~;
}
s/\Q$from\E/$to/;
