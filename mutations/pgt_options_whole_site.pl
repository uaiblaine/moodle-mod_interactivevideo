# PGT_options_whole_site: A select filter offers values held outside the population.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~WHERE d.fieldid = $fieldid AND {$this->populationsql}",~;
    $to0 = q~WHERE d.fieldid = $fieldid",~;
}
BEGIN {
    $from1 = q~                $params = $this->populationparams;
~;
    $to1 = q~                $params = [];
~;
}
s/\Q$from0\E/$to0/;
s/\Q$from1\E/$to1/;
