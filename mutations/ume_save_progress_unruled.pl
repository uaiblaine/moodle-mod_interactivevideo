# UME_save_progress_unruled: save_progress() no longer asks for the rule.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~// The browser's un-mark of a completed interaction follows the learner's own-clear rule.
            true~;
    $to = q~// The browser's un-mark of a completed interaction follows the learner's own-clear rule.
            false~;
}
s/\Q$from\E/$to/;
