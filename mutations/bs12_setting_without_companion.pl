# bs12_setting_without_companion: Offer the destination setting without the companion.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (\\mod_interactivevideo\\local\\bunnystream::available()) {~;
    $to = q~if (true) {~;
}
s/\Q$from\E/$to/;
