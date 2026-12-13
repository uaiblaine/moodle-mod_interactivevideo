# bf07_hidden_answer_assumed: Read the companion's hidden-category keys as always present.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            'canshowhidden' => !empty($answer['canshowhidden']),~;
    $to = q~            'canshowhidden' => (bool) $answer['canshowhidden'],~;
}
s/\Q$from\E/$to/;
