# VS02_view_not_asked: the view capability is left to course entry alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        require_capability('mod/interactivevideo:view', $context);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
