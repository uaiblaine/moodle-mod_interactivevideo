# PL_view_builds_its_id: the player page builds the module id itself again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~PlayerLoader.load(vtype, url, ~;
    $to = q~require(['mod_interactivevideo/player/' + vtype], ~;
}
s/\Q$from\E/$to/;
