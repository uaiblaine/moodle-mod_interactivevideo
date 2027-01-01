# BU_ANY_AREA_WRITTEN: a package writes to whatever file area it names.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!in_array($filearea, ['content', 'itext1', 'itext2', 'itext3', 'asset'], true)) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
