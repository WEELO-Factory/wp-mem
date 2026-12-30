function isSpace(ch) {
	return ch === ' ' || ch === '\t';
}

function skipSpaces(source, index) {
	while (index < source.length && isSpace(source[index])) {
		index += 1;
	}
	return index;
}

function parseSingleQuoted(source, start) {
	let i = start + 1;
	let value = '';
	while (i < source.length) {
		const ch = source[i];
		if (ch === "'") {
			if (source[i + 1] === "'") {
				value += "'";
				i += 2;
				continue;
			}
			return { value, next: i + 1 };
		}
		value += ch;
		i += 1;
	}
	throw new Error('Unterminated single-quoted NEON string');
}

function parseDoubleQuoted(source, start) {
	let i = start + 1;
	let value = '';
	while (i < source.length) {
		const ch = source[i];
		if (ch === '"') {
			return { value, next: i + 1 };
		}
		if (ch === '\\') {
			const next = source[i + 1];
			const escapes = { n: '\n', t: '\t', r: '\r', '"': '"', '\\': '\\' };
			if (next === undefined) {
				throw new Error('Unterminated escape in double-quoted NEON string');
			}
			value += Object.hasOwn(escapes, next) ? escapes[next] : next;
			i += 2;
			continue;
		}
		value += ch;
		i += 1;
	}
	throw new Error('Unterminated double-quoted NEON string');
}

function parseUnquoted(source, start) {
	let i = start;
	while (i < source.length) {
		const ch = source[i];
		if (ch === '#' || ch === ',' || ch === ']' || ch === '}' || ch === '\n') {
			break;
		}
		i += 1;
	}
	const raw = source.slice(start, i).trimEnd();
	if (raw === 'true') return { value: true, next: i };
	if (raw === 'false') return { value: false, next: i };
	if (raw === 'null') return { value: null, next: i };
	if (/^-?(?:0|[1-9]\d*)(?:\.\d+)?$/.test(raw)) return { value: Number(raw), next: i };
	return { value: raw, next: i };
}

function parseInlineValue(source, start) {
	const i = skipSpaces(source, start);
	const ch = source[i];
	if (ch === "'") return parseSingleQuoted(source, i);
	if (ch === '"') return parseDoubleQuoted(source, i);
	if (ch === '[') return parseInlineArray(source, i);
	if (ch === '{') return parseInlineHash(source, i);
	return parseUnquoted(source, i);
}

function parseInlineArray(source, start) {
	const items = [];
	let i = skipSpaces(source, start + 1);
	if (source[i] === ']') return { value: items, next: i + 1 };
	while (i < source.length) {
		const parsed = parseInlineValue(source, i);
		items.push(parsed.value);
		i = skipSpaces(source, parsed.next);
		if (source[i] === ',') {
			i = skipSpaces(source, i + 1);
			if (source[i] === ']') return { value: items, next: i + 1 };
			continue;
		}
		if (source[i] === ']') return { value: items, next: i + 1 };
		throw new Error('Expected comma or closing bracket in NEON array');
	}
	throw new Error('Unterminated NEON array');
}

function parseInlineHash(source, start) {
	const value = {};
	let i = skipSpaces(source, start + 1);
	if (source[i] === '}') return { value, next: i + 1 };
	while (i < source.length) {
		const keyParsed = parseInlineValue(source, i);
		i = skipSpaces(source, keyParsed.next);
		if (source[i] !== ':' && source[i] !== '=') {
			throw new Error('Expected key/value separator in NEON hash');
		}
		const valueParsed = parseInlineValue(source, i + 1);
		value[String(keyParsed.value)] = valueParsed.value;
		i = skipSpaces(source, valueParsed.next);
		if (source[i] === ',') {
			i = skipSpaces(source, i + 1);
			if (source[i] === '}') return { value, next: i + 1 };
			continue;
		}
		if (source[i] === '}') return { value, next: i + 1 };
		throw new Error('Expected comma or closing brace in NEON hash');
	}
	throw new Error('Unterminated NEON hash');
}

function lineIndent(line) {
	let indent = 0;
	while (indent < line.length && (line[indent] === '\t' || line[indent] === ' ')) {
		indent += 1;
	}
	return indent;
}

function stripComment(line) {
	let i = 0;
	while (i < line.length) {
		const ch = line[i];
		if (ch === "'") {
			i = parseSingleQuoted(line, i).next;
			continue;
		}
		if (ch === '"') {
			i = parseDoubleQuoted(line, i).next;
			continue;
		}
		if (ch === '#') {
			return line.slice(0, i).trimEnd();
		}
		i += 1;
	}
	return line.trimEnd();
}

function parseKey(line, start) {
	const i = skipSpaces(line, start);
	if (line[i] === "'" || line[i] === '"') {
		const parsed = parseInlineValue(line, i);
		const after = skipSpaces(line, parsed.next);
		if (line[after] !== ':') {
			throw new Error(`Expected ':' after NEON key on: ${line}`);
		}
		return { key: String(parsed.value), next: after + 1 };
	}
	let j = i;
	while (j < line.length && line[j] !== ':' && line[j] !== '=') {
		j += 1;
	}
	if (j >= line.length) {
		throw new Error(`Expected NEON key on: ${line}`);
	}
	return { key: line.slice(i, j).trim(), next: j + 1 };
}

export function parseNeon(source) {
	const rawLines = source.replace(/^\uFEFF/, '').split(/\r?\n/);
	const lines = [];
	for (const raw of rawLines) {
		const stripped = stripComment(raw);
		if (stripped.trim() === '') continue;
		lines.push({ indent: lineIndent(stripped), text: stripped.trim(), raw: stripped });
	}

	let index = 0;

	function parseBlock(minIndent) {
		if (index >= lines.length || lines[index].indent < minIndent) {
			return null;
		}
		if (lines[index].text === '-' || lines[index].text.startsWith('- ')) {
			return parseList(lines[index].indent);
		}
		return parseMap(lines[index].indent);
	}

	function parseList(indent) {
		const items = [];
		while (index < lines.length && lines[index].indent === indent && (lines[index].text === '-' || lines[index].text.startsWith('- '))) {
			const rest = lines[index].text === '-' ? '' : lines[index].text.slice(2).trim();
			index += 1;
			if (rest === '') {
				items.push(parseBlock(indent + 1));
				continue;
			}
			items.push(parseInlineValue(rest, 0).value);
		}
		return items;
	}

	function parseMap(indent) {
		const value = {};
		while (index < lines.length && lines[index].indent === indent && lines[index].text !== '-' && !lines[index].text.startsWith('- ')) {
			const line = lines[index];
			const keyParsed = parseKey(line.raw, line.indent);
			const rest = line.raw.slice(keyParsed.next).trim();
			index += 1;
			if (rest === '') {
				value[keyParsed.key] = parseBlock(indent + 1);
			} else {
				value[keyParsed.key] = parseInlineValue(rest, 0).value;
			}
		}
		return value;
	}

	if (lines.length === 0) return {};
	const parsed = parseBlock(lines[0].indent);
	if (index !== lines.length) {
		throw new Error(`Unexpected NEON content at indent ${lines[index].indent}: ${lines[index].text}`);
	}
	return parsed;
}
