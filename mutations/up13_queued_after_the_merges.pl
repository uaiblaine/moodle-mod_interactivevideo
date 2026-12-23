# UP13_queued_after_the_merges: the work is queued only when every learner has been merged.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        settle_merged_progress::queue($pairs);
~;
    $end = q~        return $pairs;
~;
}
s/\Q$from\E(.*?)\Q$end\E/$1$from$end/s;
