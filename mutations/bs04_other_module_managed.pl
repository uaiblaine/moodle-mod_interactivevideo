# bs04_other_module_managed: Treat a module of another type as an interactive video.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            if ($cm->modname !== 'interactivevideo') {~;
    $to = q~            if (false) {~;
}
s/\Q$from\E/$to/;
