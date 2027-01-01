# BU_NOT_A_PACKAGE_PASSES: a file without a readable annotations.json is imported as an empty package.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            throw new \\moodle_exception('importnotapackage', 'mod_interactivevideo');
~;
    $to = q~            $annotations = [];
~;
}
s/\Q$from\E/$to/;
