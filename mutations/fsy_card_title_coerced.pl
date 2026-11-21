# FSY_card_title_coerced: The course page reads the card's name with data(), which coerces it.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$card.attr('data-title')~;
    $to = q~$card.data('title')~;
}
s/\Q$from\E/$to/;
