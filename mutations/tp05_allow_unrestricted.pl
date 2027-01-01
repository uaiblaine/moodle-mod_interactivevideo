# TP05_allow_unrestricted: An iframe keeps every permission its allow attribute delegates.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                if (in_array($feature, self::ALLOWED_FEATURES, true)) {
~;
    $to = q~                if ($feature !== '') {
~;
}
s/\Q$from\E/$to/;
