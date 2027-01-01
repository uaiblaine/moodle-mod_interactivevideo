# R02_surfaces_kept: dialog, fencedframe, map and area survive.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        'dialog', 'fencedframe', 'map', 'area',~;
    $to = q~~;
}
s/\Q$from\E/$to/;
