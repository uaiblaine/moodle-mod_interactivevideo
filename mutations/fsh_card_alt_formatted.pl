# FSH_card_alt_formatted: The default card's poster alt text takes the formatted name raw.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~alt="{{plainname}}"~;
    $to = q~alt="{{{formattedname}}}"~;
}
s/\Q$from\E/$to/;
