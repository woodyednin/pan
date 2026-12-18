#!/bin/sh
# pan - PHP manual pages in your terminal
#
#   pan array_reverse        show a page (case-insensitive; DateTime::add,
#                            DateTime->add, datetime.add and foo() all work)
#   pan -k WORD              search names and summaries
#   pan -u                   update (git pull)
#   pan -l                   list every page name
#   pan -w NAME              print the page's file path

set -u

# resolve the repo directory, following symlinks to this script
self=$0
while [ -L "$self" ]; do
	link=$(readlink "$self")
	case $link in
		/*) self=$link ;;
		*) self=$(dirname "$self")/$link ;;
	esac
done
PAN_DIR=$(cd "$(dirname "$self")" && pwd)
INDEX=$PAN_DIR/index.tsv

usage() {
	sed -n '2,10s/^# \{0,1\}//p' "$0"
}

die() { printf 'pan: %s\n' "$*" >&2; exit 1; }

[ -f "$INDEX" ] || die "index not found at $INDEX"

# print the file name for a page name, or nothing
lookup() {
	q=$(printf '%s' "$1" | tr '[:upper:]' '[:lower:]' | sed 's/()$//; s/->/::/')
	awk -F '\t' -v q="$q" '
		tolower($1) == q { print $2; found = 1; exit }
		END { if (!found) exit 1 }
	' "$INDEX" && return 0
	# dotted form: datetime.add -> man3/datetime.add.3
	f=$(printf '%s' "$q" | sed 's/::/./').3
	[ -f "$PAN_DIR/man3/$f" ] && { printf '%s\n' "$f"; return 0; }
	return 1
}

show() {
	file=$PAN_DIR/man3/$1
	if man -l /dev/null >/dev/null 2>&1; then
		exec man -l "$file"
	elif command -v mandoc >/dev/null 2>&1; then
		exec mandoc -a "$file"
	elif command -v groff >/dev/null 2>&1; then
		groff -man -Tutf8 "$file" | ${PAGER:-less -R}
	else
		exec man "$file"
	fi
}

[ $# -gt 0 ] || { usage; exit 1; }

case $1 in
	-h|--help)
		usage ;;
	-u|--update)
		git -C "$PAN_DIR" pull --ff-only ;;
	-l|--list)
		cut -f1 "$INDEX" ;;
	-k|--search)
		[ $# -ge 2 ] || die "usage: pan -k WORD"
		awk -F '\t' -v q="$2" '
			BEGIN { q = tolower(q) }
			index(tolower($1), q) || index(tolower($3), q) { printf "%s - %s\n", $1, $3; n++ }
			END { if (!n) exit 1 }
		' "$INDEX" || die "nothing found for '$2'" ;;
	-w|--where)
		[ $# -ge 2 ] || die "usage: pan -w NAME"
		f=$(lookup "$2") || die "no page for '$2'"
		printf '%s\n' "$PAN_DIR/man3/$f" ;;
	-*)
		die "unknown option '$1' (try pan -h)" ;;
	*)
		if f=$(lookup "$1"); then
			show "$f"
		else
			printf "pan: no page for '%s'\n" "$1" >&2
			q=$(printf '%s' "$1" | tr '[:upper:]' '[:lower:]' | sed 's/()$//')
			sugg=$(awk -F '\t' -v q="$q" 'index(tolower($1), q) { print "  " $1; if (++n == 10) exit }' "$INDEX")
			[ -n "$sugg" ] && printf 'did you mean:\n%s\n' "$sugg" >&2
			exit 1
		fi ;;
esac
