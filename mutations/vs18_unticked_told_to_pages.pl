# VS18_unticked_told_to_pages: a page is told of a source nobody ticked.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~(!$isticked && self::stored_type($context) !== $type) || ~;
    $to = q~~;
}
s/\Q$from\E/$to/;
