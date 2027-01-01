# MLP_FRAGMENT_KEPT: the fragment stays in the URL compared, cached and fetched.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        $url = explode('#', $url, 2)[0];
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
