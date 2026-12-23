# UP03_upgrade_owes_nothing: what follows a merge is never queued.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        settle_merged_progress::queue($pairs);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
