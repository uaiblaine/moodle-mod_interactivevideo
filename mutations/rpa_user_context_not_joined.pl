# RPA_user_context_not_joined: The report rows come without the learners' context ids.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~uctx.id AS contextid~;
    $to = q~NULL AS contextid~;
}
s/\Q$from\E/$to/g;
