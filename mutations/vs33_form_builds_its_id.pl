# VS33_form_builds_its_id: the activity form builds the module id itself again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~PlayerLoader.load(type, url, function(VP) {~;
    $to = q~require(['mod_interactivevideo/player/' + type], function(VP) {~;
}
s/\Q$from\E/$to/;
