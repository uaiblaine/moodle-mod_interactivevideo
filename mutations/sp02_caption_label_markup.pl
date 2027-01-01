# SP02_caption_label_markup: a provider's caption label is parsed as markup.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~.append(document.createTextNode(caption.label))~;
    $to = q~.append(caption.label)~;
}
s/\Q$from\E/$to/;
