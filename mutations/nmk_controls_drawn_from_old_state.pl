# NMK_controls_drawn_from_old_state: The player draws the delete control before it takes the saved state.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                    if (completion !== undefined && completion !== null) {
                        this.options.isCompleted = Number(completion) > 0;
                    }

                    renderAnnotationItems(annotations, this.start, this.totaltime);
~;
    $to = q~                    renderAnnotationItems(annotations, this.start, this.totaltime);
                    if (completion !== undefined && completion !== null) {
                        this.options.isCompleted = Number(completion) > 0;
                    }
~;
}
s/\Q$from\E/$to/;
