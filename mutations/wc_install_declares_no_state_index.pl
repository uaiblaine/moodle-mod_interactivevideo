# WC_install_declares_no_state_index: install.xml forgets the state walk's index.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        <INDEX NAME="timecompletedid" UNIQUE="false" FIELDS="timecompleted, id" COMMENT="Reconciler state pass: keyset walk of rows completed since its watermark"/>
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
