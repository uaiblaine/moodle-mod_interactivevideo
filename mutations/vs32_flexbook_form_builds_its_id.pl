# VS32_flexbook_form_builds_its_id: the flexbook form builds the module id itself again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~PlayerLoader.load(type, url, resolve);~;
    $to = q~require(['mod_interactivevideo/player/' + type], resolve);~;
}
s/\Q$from\E/$to/;
