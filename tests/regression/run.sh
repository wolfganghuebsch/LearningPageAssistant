#!/bin/sh
# Regression check of the Learning Page Assistant: runs all steps of one or more test cases with real AI requests.
#
#   sh run.sh <label> <case> [<case> ...]
#
# The cases run side by side (one process chain each); the steps of a case run one after the other, as a teacher
# would press the buttons: import, Musterseite anwenden, Fehlende Infos ergänzen, Automatisch optimieren and
# Individuell optimieren, each saved before the next. Afterwards: php check.php <label> [<label before>].
# Inside the ILIAS container: docker exec <container> sh <plugin>/tests/regression/run.sh before ls4a db2724
set -u
here=$(dirname "$0")
label=$1
shift
data=/var/iliasdata/ilias/ilias/xlpa_regression
for case in "$@"; do
    (
        # A label is used once: a second run needs a new label, so that no result is overwritten.
        if [ -e "$data/runs/$label/$case/state.json" ]; then
            echo "$case: label $label already used" >> "$data/runs/$label/$case/log.txt"
            exit 1
        fi
        mkdir -p "$data/runs/$label/$case"
        for step in import place template save fill save auto_plan auto_own auto_colleague auto_learner save \
                indiv_learner indiv_own save; do
            php "$here/step.php" "$case" "$label" "$step" >> "$data/runs/$label/$case/log.txt" 2>&1
        done
        echo "$case done" >> "$data/runs/$label/$case/log.txt"
    ) &
done
wait
echo "all done: $label"
