# UMH_unmark_deletes_log: the learner's own un-mark deletes their log row and its files again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!$ownunmark) {
                        $params = [~;
    $to = q~if (true) {
                        $params = [~;
}
s/\Q$from\E/$to/;
