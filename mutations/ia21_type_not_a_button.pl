# IA21_TYPE_NOT_A_BUTTON: A type of the editor's list is not a button.
BEGIN {
    $from = q~<button type="button" class="iv-plain-button iv-font-weight-bold contenttype-title">~;
    $to = q~<span class="iv-font-weight-bold contenttype-title">~;
}
s/\Q$from\E/$to/;
