# RM_no_outcomes_after_commit: Rate no outcome after a merge or a repair.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~\mod_interactivevideo\local\outcome_mapping::rate_user(~;
    $to = q~array(~;
}
s/\Q$from\E/$to/;
