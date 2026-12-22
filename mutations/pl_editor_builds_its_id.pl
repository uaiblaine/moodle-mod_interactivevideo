# PL_editor_builds_its_id: the interactions editor builds the module id itself again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~PlayerLoader.load(type, url, ~;
    $to = q~require(['mod_interactivevideo/player/' + type], ~;
}
s/\Q$from\E/$to/;
