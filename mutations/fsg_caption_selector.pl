# FSG_caption_selector: The remembered caption language goes back into a selector.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~.find('[data-lang]').filter((_, el) => el.getAttribute('data-lang') === lang)~;
    $to = q~.find(`[data-lang="${lang}"]`)~;
}
s/\Q$from\E/$to/;
