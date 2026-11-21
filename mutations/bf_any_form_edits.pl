# BF_ANY_FORM_EDITS: the form of any type may open an existing interaction.
BEGIN {
    $from = q~            $refused = $this->registered_form_class((string) $this->targetitem->type) !== static::class;~;
    $to = q~            $refused = false;~;
}
s/\Q$from\E/$to/;
