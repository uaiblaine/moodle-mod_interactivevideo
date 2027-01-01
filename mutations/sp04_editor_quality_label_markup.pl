# SP04_editor_quality_label_markup: a provider's quality label is parsed as markup in the editor.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~.append(document.createTextNode(qualitiesLabel[i]))~;
    $to = q~.append(qualitiesLabel[i])~;
}
s/\Q$from\E/$to/;
