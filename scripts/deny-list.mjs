import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'

/**
 * Reads a deny file: `/regex/flags` lines match file content, `path:/regex/flags`
 * lines match file paths only, and any other line is a literal.
 */
export function readDenyList(file) {
	const denied = { literals: [], patterns: [], pathPatterns: [] }
	if (!file) return denied
	for (const line of readFileSync(resolve(file), 'utf8').split(/\r?\n/).filter(Boolean)) {
		const match = /^(path:)?\/(.+)\/([a-z]*)$/.exec(line)
		if (!match) denied.literals.push(line)
		else (match[1] ? denied.pathPatterns : denied.patterns).push(new RegExp(match[2], match[3]))
	}
	return denied
}
