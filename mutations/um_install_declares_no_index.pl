# UM_install_declares_no_index: install.xml forgets the completion index.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        <INDEX NAME="timecreatedid" UNIQUE="false" FIELDS="timecreated, id" COMMENT="Incremental reconciler: keyset walk of rows created since the watermark"/>
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
