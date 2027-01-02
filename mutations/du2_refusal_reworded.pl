# DU2_refusal_reworded: a refused list is reported under a general error.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        interactivevideo_dndupload_undo($uploadinfo, $transaction, $e);
        throw $e;
~;
    $to = q~        interactivevideo_dndupload_undo($uploadinfo, $transaction, $e);
        throw new moodle_exception('errorcreatingactivity', 'moodle', '', 'interactivevideo');
~;
}
s/\Q$from\E/$to/;
