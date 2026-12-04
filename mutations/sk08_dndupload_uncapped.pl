# SK08_dndupload_uncapped: A dropped list of any length is read.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        throw new moodle_exception('dnduploadtoomanyrows', 'mod_interactivevideo', null, INTERACTIVEVIDEO_DNDUPLOAD_MAX_ROWS);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
