# I_restore_keeps_unmapped_details: Keep a completion detail whose interaction the restore did not bring.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            $newitemid = $this->get_mappingid('annotationitems', $detail->id);
            if (!$newitemid) {
                continue;
            }
~;
    $to = q~            $newitemid = $this->get_mappingid('annotationitems', $detail->id);
~;
}
s/\Q$from\E/$to/;
