<?php
/*
 * build.php - convert the PHP manual's DocBook source (php/doc-en) into man pages.
 *
 * usage: php tools/build.php /path/to/doc-en /path/to/output-dir
 *
 * Reads the XML as data only; nothing from the doc repos is executed.
 * Writes <out>/man3/*.3 and <out>/index.tsv (name, file, purpose).
 */
declare(strict_types=1);

if ($argc < 3) {
	fwrite(STDERR, "usage: php {$argv[0]} DOC_EN_DIR OUT_DIR\n");
	exit(1);
}
$SRC = rtrim($argv[1], '/');
$OUT = rtrim($argv[2], '/');

/* ------------------------------------------------------------------ entities */

$ENT = ['nbsp' => "\u{00A0}"]; # name => xml fragment
$entFiles = array_merge(glob("$SRC/*.ent"), glob("$SRC/entities/*.ent"), glob("$SRC/reference/*/*.ent"), glob("$SRC/reference/*/*/*.ent"));
foreach ($entFiles as $f) {
	preg_match_all('~<entity\s+name="([^"]+)"\s*>(.*?)</entity>|<entity\s+name="([^"]+)"\s*/>~s',
		file_get_contents($f), $m, PREG_SET_ORDER);
	foreach ($m as $x) {
		if (!empty($x[3])) $ENT[$x[3]] = '';
		else $ENT[$x[1]] = $x[2];
	}
}
foreach ($entFiles as $f) {
	preg_match_all('~<!ENTITY\s+([^\s%]+)\s+([\'"])(.*?)\2\s*>~s', file_get_contents($f), $m, PREG_SET_ORDER);
	foreach ($m as $x) $ENT[$x[1]] = $x[3];
}

$UNKNOWN = []; # name => count
function expand_entities(string $xml): string {
	global $ENT, $UNKNOWN;
	for ($i = 0; $i < 8; $i++) {
		$n = 0;
		$xml = preg_replace_callback('~&([A-Za-z_][A-Za-z0-9._-]*);~', function ($m) use (&$n) {
			global $ENT, $UNKNOWN;
			$name = $m[1];
			if (in_array($name, ['lt', 'gt', 'amp', 'quot', 'apos'], true)) return $m[0];
			$n++;
			if (array_key_exists($name, $ENT)) return $ENT[$name];
			$UNKNOWN[$name] = ($UNKNOWN[$name] ?? 0) + 1;
			return htmlspecialchars($name, ENT_XML1);
		}, $xml);
		if ($n === 0) break;
	}
	return $xml;
}

/* --------------------------------------------------------------------- roff */

function esc(string $s): string {
	return str_replace(['\\', '-'], ['\\e', '\\-'], $s);
}
function norm_ws(string $s): string {
	return preg_replace('~\s+~u', ' ', $s);
}
/* make a text line safe to start a roff line */
function line(string $s): string {
	$s = trim($s);
	if ($s === '') return '';
	if ($s[0] === '.' || $s[0] === "'") $s = '\\&' . $s;
	return $s . "\n";
}
function verbatim(string $s): string {
	$s = preg_replace('~^\s*\n|\n\s*$~', '', str_replace("\r", '', $s));
	$out = '';
	foreach (explode("\n", rtrim($s)) as $l) {
		$l = esc(str_replace("\t", '    ', $l));
		if ($l !== '' && ($l[0] === '.' || $l[0] === "'")) $l = '\\&' . $l;
		$out .= $l . "\n";
	}
	return $out;
}

const BLOCKS = [
	'para', 'simpara', 'formalpara', 'programlisting', 'screen', 'literallayout', 'synopsis',
	'example', 'informalexample', 'variablelist', 'itemizedlist', 'orderedlist', 'simplelist',
	'note', 'warning', 'caution', 'tip', 'important', 'table', 'informaltable', 'segmentedlist',
	'methodsynopsis', 'constructorsynopsis', 'destructorsynopsis', 'classsynopsis',
	'refsect2', 'refsect3', 'section', 'title', 'blockquote', 'procedure', 'mediaobject',
];
function is_block(DOMNode $n): bool {
	return $n instanceof DOMElement && in_array($n->localName, BLOCKS, true);
}

function xref_text(string $id): string {
	if (preg_match('~^function\.(.+)$~', $id, $m)) return str_replace('-', '_', $m[1]) . '()';
	if (preg_match('~^([a-z0-9_-]+)\.([a-z0-9_-]+)$~', $id, $m) && !in_array($m[1], ['class', 'book', 'ref', 'language', 'intro', 'ini', 'faq', 'features', 'install', 'migration', 'reserved', 'regexp', 'context', 'wrappers'], true))
		return $m[1] . '::' . str_replace('-', '_', $m[2]) . '()';
	if (preg_match('~^class\.(.+)$~', $id, $m)) return $m[1];
	return $id;
}

function type_text(DOMElement $t): string {
	$kids = [];
	foreach ($t->childNodes as $c) if ($c instanceof DOMElement && $c->localName === 'type') $kids[] = $c;
	if (!$kids) return trim(norm_ws($t->textContent));
	$parts = array_map('type_text', $kids);
	$cls = $t->getAttribute('class');
	if ($cls === 'union' && count($parts) === 2 && in_array('null', $parts, true)) {
		$other = $parts[0] === 'null' ? $parts[1] : $parts[0];
		if (!str_contains($other, '&')) return '?' . $other;
	}
	return implode($cls === 'intersection' ? '&' : '|', $parts);
}

/* inline content -> roff string (single logical line) */
function inline(DOMNode $n): string {
	$s = '';
	foreach ($n->childNodes as $c) {
		if ($c instanceof DOMText || $c instanceof DOMCdataSection) { $s .= esc(norm_ws($c->nodeValue)); continue; }
		if (!$c instanceof DOMElement) continue;
		$name = $c->localName;
		switch ($name) {
			case 'function':
				$t = trim(norm_ws($c->textContent));
				if ($t !== '' && !str_ends_with($t, ')')) $t .= '()';
				$s .= '\\fB' . esc($t) . '\\fR'; break;
			case 'methodname':
				$s .= '\\fB' . esc(trim(norm_ws($c->textContent))) . '\\fR'; break;
			case 'parameter':
				$t = trim(norm_ws($c->textContent));
				$s .= '\\fI' . esc(($t !== '' && $t[0] !== '$' && $t !== '...') ? '$' . $t : $t) . '\\fR'; break;
			case 'varname':
				$s .= '\\fI' . esc(trim(norm_ws($c->textContent))) . '\\fR'; break;
			case 'emphasis': case 'replaceable': case 'citetitle': case 'firstterm':
				$s .= ($c->getAttribute('role') === 'bold' || $c->getAttribute('role') === 'strong' ? '\\fB' : '\\fI')
					. inline($c) . '\\fR'; break;
			case 'constant': case 'type': case 'classname': case 'interfacename': case 'enumname':
			case 'exceptionname': case 'literal': case 'code': case 'command': case 'option':
			case 'property': case 'filename': case 'envar': case 'userinput': case 'computeroutput':
			case 'systemitem': case 'markup': case 'tag': case 'modifier': case 'enumidentifier':
				$s .= '\\fB' . ($name === 'type' ? esc(type_text($c)) : inline($c)) . '\\fR'; break;
			case 'link':
				$t = inline($c);
				if (trim($t) === '') {
					$t = $c->hasAttribute('linkend') ? esc(xref_text($c->getAttribute('linkend')))
						: esc($c->getAttributeNS('http://www.w3.org/1999/xlink', 'href'));
				}
				$s .= $t; break;
			case 'xref':
				$s .= esc(xref_text($c->getAttribute('linkend'))); break;
			case 'quote':
				$s .= '\\(lq' . inline($c) . '\\(rq'; break;
			case 'footnote': case 'indexterm': case 'remark':
				break;
			case 'title':
				break;
			default:
				if (is_block($c)) $s .= ' ' . trim(blocks($c, true)) . ' ';
				else $s .= inline($c);
		}
	}
	return $s;
}

/* block-level rendering. $first: suppress leading .PP (for list items) */
function blocks(DOMNode $n, bool $nested = false): string {
	$out = '';
	$buf = '';
	$flush = function () use (&$buf, &$out) {
		if (trim($buf) !== '') $out .= ".PP\n" . line(norm_ws($buf));
		$buf = '';
	};
	foreach ($n->childNodes as $c) {
		if (!$c instanceof DOMElement) {
			if ($c instanceof DOMText || $c instanceof DOMCdataSection) $buf .= esc(norm_ws($c->nodeValue));
			continue;
		}
		if (!is_block($c)) { $buf .= inline_one($c); continue; }
		$flush();
		$out .= block($c);
	}
	$flush();
	return $out;
}
/* render a single inline element (wrap it so inline() sees it as a child) */
function inline_one(DOMElement $e): string {
	$doc = $e->ownerDocument;
	$frag = $doc->createElement('x');
	$frag->appendChild($e->cloneNode(true));
	return inline($frag);
}

function block(DOMElement $e): string {
	switch ($e->localName) {
		case 'para': case 'simpara':
			return blocks($e);
		case 'formalpara':
			$t = '';
			foreach ($e->childNodes as $c) if ($c instanceof DOMElement && $c->localName === 'title') $t = inline($c);
			return ($t !== '' ? ".PP\n" . line('\\fB' . strip_fonts(trim(norm_ws($t))) . '\\fR') : '') . blocks($e);
		case 'title':
			return ".PP\n" . line('\\fB' . strip_fonts(trim(norm_ws(inline($e)))) . '\\fR');
		case 'programlisting': case 'screen': case 'literallayout': case 'synopsis':
			return ".PP\n.RS 4\n.nf\n" . verbatim($e->textContent) . ".fi\n.RE\n";
		case 'example': case 'informalexample':
			return blocks($e);
		case 'blockquote': case 'procedure':
			return ".RS 4\n" . blocks($e) . ".RE\n";
		case 'note': case 'warning': case 'caution': case 'tip': case 'important':
			$label = ucfirst($e->localName);
			$body = blocks($e);
			return ".PP\n" . line("\\fB$label:\\fR") . ".RS 4\n" . $body . ".RE\n";
		case 'variablelist':
			$s = '';
			foreach ($e->childNodes as $c) {
				if (!$c instanceof DOMElement) continue;
				if ($c->localName === 'title') { $s .= block($c); continue; }
				if ($c->localName !== 'varlistentry') continue;
				$terms = []; $item = null;
				foreach ($c->childNodes as $d) {
					if (!$d instanceof DOMElement) continue;
					if ($d->localName === 'term') $terms[] = trim(norm_ws(inline($d)));
					if ($d->localName === 'listitem') $item = $d;
				}
				$s .= ".PP\n" . line(implode(', ', $terms)) . ".RS 4\n" . ($item ? blocks($item) : '') . ".RE\n";
			}
			return $s;
		case 'itemizedlist': case 'orderedlist':
			$s = ''; $i = 0;
			foreach ($e->childNodes as $c) {
				if (!$c instanceof DOMElement || $c->localName !== 'listitem') {
					if ($c instanceof DOMElement && $c->localName === 'title') $s .= block($c);
					continue;
				}
				$i++;
				$mark = $e->localName === 'orderedlist' ? "$i." : '\\(bu';
				$body = blocks($c);
				$body = preg_replace('~^\.PP\n~', '', $body);
				$s .= ".IP $mark 4\n" . preg_replace('~^\.PP$~m', '.IP "" 4', $body);
			}
			return $s . ".PP\n";
		case 'simplelist':
			$items = [];
			foreach ($e->childNodes as $c) if ($c instanceof DOMElement && $c->localName === 'member') $items[] = trim(norm_ws(inline($c)));
			if ($e->getAttribute('type') === 'inline') return ".PP\n" . line(implode(', ', $items));
			$s = '';
			foreach ($items as $it) $s .= ".IP \\(bu 4\n" . line($it);
			return $s . ".PP\n";
		case 'table': case 'informaltable':
			return table($e);
		case 'segmentedlist':
			return ".PP\n" . line(norm_ws(inline($e)));
		case 'methodsynopsis': case 'constructorsynopsis': case 'destructorsynopsis':
			return ".PP\n" . line(synopsis($e));
		case 'refsect2': case 'refsect3': case 'section':
			$s = '';
			foreach ($e->childNodes as $c) {
				if ($c instanceof DOMElement && $c->localName === 'title') { $s .= ".SS " . trim(norm_ws(strip_fonts(inline($c)))) . "\n"; }
			}
			$tmp = $e->cloneNode(true);
			foreach (iterator_to_array($tmp->childNodes) as $c) if ($c instanceof DOMElement && $c->localName === 'title') $tmp->removeChild($c);
			return $s . blocks($tmp);
		case 'classsynopsis': case 'mediaobject':
			return '';
	}
	return blocks($e);
}

function strip_fonts(string $s): string {
	return preg_replace('~\\\\f[BIRP]~', '', $s);
}

function table(DOMElement $e): string {
	$s = '';
	$title = '';
	foreach ($e->childNodes as $c) if ($c instanceof DOMElement && $c->localName === 'title') $title = trim(norm_ws(inline($c)));
	if ($title !== '') $s .= ".PP\n" . line('\\fB' . strip_fonts($title) . '\\fR');
	$xp = new DOMXPath($e->ownerDocument);
	$xp->registerNamespace('db', 'http://docbook.org/ns/docbook');
	$head = [];
	foreach ($xp->query('.//db:thead/db:row/db:entry', $e) as $c) $head[] = trim(norm_ws(strip_fonts(inline($c))));
	$isChangelog = count($head) === 2 && $head[0] === 'Version';
	foreach ($xp->query('.//db:tbody/db:row', $e) as $row) {
		$cells = [];
		foreach ($xp->query('db:entry', $row) as $c) $cells[] = $c;
		if (!$cells) continue;
		$tag = trim(norm_ws(inline($cells[0])));
		$s .= ".PP\n" . line($isChangelog || !$head ? $tag : '\\fB' . strip_fonts($tag) . '\\fR') . ".RS 4\n";
		for ($i = 1; $i < count($cells); $i++) {
			$body = blocks($cells[$i]);
			if (count($cells) > 2 && isset($head[$i]) && trim($body) !== '') $body = ".PP\n" . line("\\fI{$head[$i]}:\\fR") . preg_replace('~^\.PP\n~', '', $body);
			$s .= $body;
		}
		$s .= ".RE\n";
	}
	return $s;
}

function synopsis(DOMElement $e): string {
	$mods = []; $ret = ''; $name = ''; $params = []; $void = false;
	foreach ($e->childNodes as $c) {
		if (!$c instanceof DOMElement) continue;
		switch ($c->localName) {
			case 'modifier':
				if ($c->getAttribute('role') !== 'attribute') $mods[] = trim($c->textContent); break;
			case 'type': $ret = type_text($c); break;
			case 'methodname': $name = trim(norm_ws($c->textContent)); break;
			case 'void': $void = true; break;
			case 'methodparam':
				$pt = ''; $pn = ''; $init = ''; $ref = false; $attrs = [];
				foreach ($c->childNodes as $d) {
					if (!$d instanceof DOMElement) continue;
					if ($d->localName === 'type') $pt = type_text($d);
					if ($d->localName === 'parameter') { $pn = trim($d->textContent); $ref = $d->getAttribute('role') === 'reference'; }
					if ($d->localName === 'initializer') $init = trim(norm_ws($d->textContent));
					if ($d->localName === 'modifier' && $d->getAttribute('role') === 'attribute') $attrs[] = trim($d->textContent);
				}
				$p = ($attrs ? esc(implode(' ', $attrs)) . ' ' : '')
					. ($pt !== '' ? esc($pt) . ' ' : '')
					. '\\fI' . ($ref ? '&' : '') . ($c->getAttribute('rep') === 'repeat' ? '...' : '') . '$' . esc($pn) . '\\fR';
				if ($init !== '') $p .= ' = ' . esc($init);
				$params[] = $p;
				break;
		}
	}
	if ($e->localName === 'constructorsynopsis' && $ret === '') $ret = '';
	$s = ($mods ? esc(implode(' ', $mods)) . ' ' : '') . '\\fB' . esc($name) . '\\fR(' . implode(', ', $params) . ')';
	if ($ret !== '') $s .= ': ' . esc($ret);
	return $s;
}

/* ----------------------------------------------------------------- refentry */

function man_filename(string $name): string {
	$f = strtolower(str_replace(['::', '->', '\\'], ['.', '.', '-'], $name));
	return preg_replace('~[^a-z0-9._-]~', '_', $f) . '.3';
}

function render_refentry(DOMElement $re, string $date): ?array {
	$xp = new DOMXPath($re->ownerDocument);
	$xp->registerNamespace('db', 'http://docbook.org/ns/docbook');
	$names = [];
	foreach ($xp->query('db:refnamediv/db:refname', $re) as $n) $names[] = trim(norm_ws($n->textContent));
	if (!$names) return null;
	$purpose = trim(norm_ws($xp->query('db:refnamediv/db:refpurpose', $re)->item(0)?->textContent ?? ''));
	$main = $names[0];

	$s = '.TH "' . esc(strtoupper($main)) . '" 3 "" "PHP Manual" "PHP Manual"' . "\n";
	$s .= ".SH NAME\n" . line(esc(implode(', ', $names)) . ' \\- ' . esc($purpose));

	foreach ($xp->query('db:refsect1', $re) as $sect) {
		$role = $sect->getAttribute('role');
		$titleEl = null;
		foreach ($sect->childNodes as $c) if ($c instanceof DOMElement && $c->localName === 'title') { $titleEl = $c; break; }
		$title = $titleEl ? strtoupper(trim(norm_ws($titleEl->textContent))) : strtoupper($role ?: 'NOTES');
		if ($titleEl) $sect->removeChild($titleEl);

		if ($role === 'description') {
			$kids = [];
			foreach ($sect->childNodes as $c) $kids[] = $c;
			$last = -1;
			foreach ($kids as $i => $c)
				if ($c instanceof DOMElement && in_array($c->localName, ['methodsynopsis', 'constructorsynopsis', 'destructorsynopsis'], true)) $last = $i;
			$syn = $re->ownerDocument->createElement('x');
			$desc = $re->ownerDocument->createElement('x');
			foreach ($kids as $i => $c) ($i <= $last ? $syn : $desc)->appendChild($c);
			$syn_s = blocks($syn);
			$desc_s = blocks($desc);
			if (trim($syn_s) !== '') $s .= ".SH SYNOPSIS\n" . $syn_s;
			if (trim($desc_s) !== '') $s .= ".SH DESCRIPTION\n" . $desc_s;
			continue;
		}
		$body = blocks($sect);
		if (trim($body) === '') continue;
		$s .= ".SH " . esc($title) . "\n" . $body;
	}
	# hand-written notes (unofficial), from notes/<page>.txt
	global $NOTES_DIR, $COMMIT;
	$nf = $NOTES_DIR . '/' . preg_replace('~\.3$~', '.txt', man_filename($main));
	if (is_file($nf)) {
		$s .= ".SH PAN NOTES (UNOFFICIAL)\n.PP\n"
			. line('\\fIThese notes are not part of the PHP manual. They were added by pan and may be incomplete or wrong.\\fR');
		foreach (preg_split('~\n\s*\n~', trim(file_get_contents($nf))) as $para) {
			if (preg_match('~^(  |\t)~', $para)) $s .= ".PP\n.RS 4\n.nf\n" . verbatim(preg_replace('~^(  |\t)~m', '', $para)) . ".fi\n.RE\n";
			else $s .= ".PP\n" . line(esc(norm_ws($para)));
		}
	}
	$s .= ".SH SOURCE\n.PP\n" . line(esc("Generated by pan from the PHP Manual (https://www.php.net/manual/). The PHP Manual is \u{00A9} the PHP Documentation Group, licensed under CC BY 3.0."));
	# tidy: drop redundant paragraph macros
	$s = preg_replace('~^\.PP\n(?=\.(?:PP|SH|SS|IP|TP)\b)~m', '', $s);
	$s = preg_replace('~^(\.S[HS] .*\n)\.PP\n~m', '$1', $s);
	$s = preg_replace('~^\.PP\n(\.RE\n)~m', '$1', $s);
	return ['names' => $names, 'purpose' => $purpose, 'roff' => $s];
}

/* --------------------------------------------------------------------- main */

$NOTES_DIR = dirname(__DIR__) . '/notes';
$COMMIT = trim((string) shell_exec('git -C ' . escapeshellarg($SRC) . ' log -1 --format=%h 2>/dev/null')) ?: 'unknown';
$date = trim((string) shell_exec('git -C ' . escapeshellarg($SRC) . ' log -1 --format=%cs 2>/dev/null')) ?: date('Y-m-d');

@mkdir("$OUT/man3", 0777, true);
foreach (glob("$OUT/man3/*.3") as $old) unlink($old);

$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($SRC, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
	if ($f->getExtension() !== 'xml') continue;
	$p = $f->getPathname();
	if (!preg_match('~/(reference|language|appendices)/~', $p)) continue;
	$files[] = $p;
}
sort($files);

$index = []; # lower name => [name, file, purpose]
$written = 0; $failed = [];
foreach ($files as $p) {
	$raw = file_get_contents($p);
	if (!str_contains($raw, '<refentry')) continue;
	$xml = expand_entities($raw);
	$xml = preg_replace('~<xi:include\b[^>]*/>~', '', $xml);
	$doc = new DOMDocument();
	if (!@$doc->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_PARSEHUGE)) { $failed[] = $p; continue; }
	$xp = new DOMXPath($doc);
	$xp->registerNamespace('db', 'http://docbook.org/ns/docbook');
	foreach ($xp->query('//db:refentry') as $re) {
		$r = render_refentry($re, $date);
		if (!$r) continue;
		$file = man_filename($r['names'][0]);
		if (file_exists("$OUT/man3/$file")) continue; # first one wins
		file_put_contents("$OUT/man3/$file", $r['roff']);
		$written++;
		foreach ($r['names'] as $n) {
			$k = strtolower($n);
			if (!isset($index[$k])) $index[$k] = [$n, $file, $r['purpose']];
		}
	}
}
ksort($index);
$tsv = '';
foreach ($index as [$n, $f, $pu]) $tsv .= str_replace("\t", ' ', $n) . "\t$f\t" . str_replace("\t", ' ', $pu) . "\n";
file_put_contents("$OUT/index.tsv", $tsv);
file_put_contents("$OUT/SOURCE", "doc-en $COMMIT $date\n");

arsort($UNKNOWN);
fprintf(STDERR, "pages: %d  index entries: %d  parse failures: %d\n", $written, count($index), count($failed));
foreach (array_slice($failed, 0, 10) as $f) fprintf(STDERR, "  failed: %s\n", $f);
if ($UNKNOWN) fprintf(STDERR, "unresolved entities (top): %s\n",
	implode(', ', array_map(fn($k, $v) => "$k($v)", array_keys(array_slice($UNKNOWN, 0, 15)), array_slice($UNKNOWN, 0, 15))));
