# DU2_refusal_reworded: a refusal is reported under a general error.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        throw interactivevideo_dndupload_reason($e);
~;
    $to = q~        throw new moodle_exception('errorcreatingactivity', 'moodle', '', 'interactivevideo');
~;
}
s/\Q$from\E/$to/;
