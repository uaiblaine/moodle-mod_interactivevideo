# VS31_flexbook_builds_its_id: the flexbook content type builds the module id itself again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~PlayerLoader.load(type, url, (VP) => {~;
    $to = q~require(['mod_interactivevideo/player/' + type], (VP) => {~;
}
s/\Q$from\E/$to/;
