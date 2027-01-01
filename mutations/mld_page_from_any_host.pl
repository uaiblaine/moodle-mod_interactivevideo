# MLD_PAGE_FROM_ANY_HOST: any allow-listed host may answer with a page.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            return self::page_allowed($url);~;
    $to = q~            return true;~;
}
s/\Q$from\E/$to/;
