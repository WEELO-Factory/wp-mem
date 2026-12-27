# Writing and editing

[Audit summary](README.md) · [Worksheet](criteria.csv) · [Writing](writing.md) · [Pages](pages.md) · [Databases](databases.md) · [Collaboration](collaboration.md) · [Portability](portability.md)

**16 features · 48 criteria** · 13 covered · 20 partial · 13 Notion · 2 hands-on

Use an authoring account and a separate reader. Prepare one meeting note, one reusable pattern, a PDF, images, audio and video. Include native keyboard and system contrast checks.

Each check keeps its original issue number and checklist position. Evidence links point to the release source. Browser links name the spec and line, unit links point to the model test, and API links point to the PHP checks run over both REST and local MCP.

### [#4](https://github.com/WEELO-Factory/wp-mem/issues/4) Create a page inside a collection

Catalog 003 · Extend · [Notion reference](https://www.notion.com/product/all-features#feature-1cWivCe8yw2h9dtDMz5dju) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L81)

4 unit tests in [editing.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/editing.test.mjs#L6) · 2 browser tests in [editing 69](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L69), [editing 106](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L106)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #4.1 | **Covered** | Create a page from inside a collection and confirm it appears there immediately. | Creating Sprint Retro immediately adds a clickable row to Sprint Tasks and leaves Team Docs unchanged. | [editing 69](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L69) |
| #4.2 | **Partial** | Reopen the page from that collection and confirm its content and membership survive a reload. | Reload checks the title and collection. Reopening checks the body separately. Assert the saved body or Notes again after a hard reload of the same record. | [editing 69](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L69) · [editing 106](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L106) · [database 51](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/database.spec.mjs#L51) · [unit 152](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/editing.test.mjs#L152) · [API databases 167](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/databases.php#L167) |
| #4.3 | **Covered** | Create a standalone page and confirm it stays outside the collection. | A standalone page stays outside the collection in the unit case and WordPress returns isRecord=false for an ordinary page. | [unit 63](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/editing.test.mjs#L63) · [API databases 213](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/databases.php#L213) |

### [#5](https://github.com/WEELO-Factory/wp-mem/issues/5) Headings, lists, checklists, toggles, quotes, dividers and callouts

Catalog 041 · Extend · [Notion reference](https://www.notion.com/product/all-features#feature-70vWIKK86BS41uXw7MzyPC) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L82)

4 unit tests in [editing.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/editing.test.mjs#L179) · 4 browser tests in [editing 150](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L150), [editing 222](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L222), [editing 285](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L285), [abilities 33](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/abilities.spec.mjs#L33)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #5.1 | **Covered** | Build meeting notes with a heading, regular list, collapsible section, quote, divider and callout. | The saved document contains every requested block, including a working disclosure and a warning callout. | [editing 150](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L150) · [abilities 33](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/abilities.spec.mjs#L33) · [API blocks 27](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/blocks.php#L27) |
| #5.2 | **Covered** | Check and uncheck individual tasks without changing neighboring items or losing their text. | Checking one task and unchecking another preserves the third state and the three task labels. | [editing 222](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L222) |
| #5.3 | **Partial** | Reload the page and confirm the check states and callout styling survive in both editing and reading views. | Both views check task states. Recheck the warning tone in the reopened editor alongside the reading view. | [editing 150](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L150) · [editing 222](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L222) · [API blocks 27](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/blocks.php#L27) |

### [#6](https://github.com/WEELO-Factory/wp-mem/issues/6) Inline text styles, links and code

Catalog 251 · Verify · [Notion reference](https://www.notion.com/product/all-features#feature-3gvcaeFxRkq0Rxt3r1HDf8) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L83)

3 unit tests in [editing.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/editing.test.mjs#L328) · 2 browser tests in [editing 308](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L308), [editing 361](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L361)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #6.1 | **Covered** | Apply bold, italics, a highlight, a link and inline code to different parts of a single paragraph. | One paragraph retains all five formats on the expected words. | [editing 308](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L308) |
| #6.2 | **Partial** | Save and reopen the page. Confirm each style stays on its original range, the link opens the intended page and the code stays inline. | Reopening checks the ranges, inline code and href. Follow the link to a controlled destination and assert arrival. | [editing 308](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L308) · [editing 361](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L361) |
| #6.3 | **Notion** | Compare the workflow with Notion. Record whether it matches, comes close or falls short, with steps to reproduce any meaningful difference. | Format the same five text ranges, reopen and follow the link. Compare the ranges and the effort to change the destination. | Compare live |

### [#7](https://github.com/WEELO-Factory/wp-mem/issues/7) Insert blocks with a slash menu

Catalog 281 · Verify · [Notion reference](https://www.notion.com/product/all-features#feature-4XVBRIYjxuD2TqYBnaRZbl) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L84)

4 unit tests in [editing.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/editing.test.mjs#L396) · 2 browser tests in [editing 404](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L404), [editing 444](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L444)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #7.1 | **Partial** | In an empty paragraph, type a slash and part of a block name. Select a result with the keyboard and insert it. | The UI matches a partial query but only inserts after typing the full name. Press Enter on a partial match and check the inserted block. | [editing 404](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L404) · [editing 444](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L444) · [unit 427](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/editing.test.mjs#L427) |
| #7.2 | **Partial** | Confirm the new block is ready for input and that cancelling a second search leaves the document unchanged. | Typing works immediately in the quote. Escape hides the menu, but the test overwrites the query. Compare the document before and immediately after cancellation. | [editing 404](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L404) · [editing 444](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L444) · [unit 451](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/editing.test.mjs#L451) |
| #7.3 | **Notion** | Compare the workflow with Notion. Record whether it matches, comes close or falls short, with steps to reproduce any meaningful difference. | Use the same short query, select by keyboard and press Escape on a second query. Compare focus and leftover text. | Compare live |

### [#8](https://github.com/WEELO-Factory/wp-mem/issues/8) Type Markdown to format a block

Catalog 175 · Verify · [Notion reference](https://www.notion.com/product/all-features#feature-2Gr4SzDhf9dE4lvmwcKrWZ) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L85)

5 unit tests in [editing.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/editing.test.mjs#L503) · 3 browser tests in [editing 481](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L481), [editing 518](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L518), [editing 534](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L534)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #8.1 | **Covered** | Type a heading prefix, an unordered list marker and a numbered list marker followed by a space in separate paragraphs. | Heading, bullet and numbered prefixes turn into the expected blocks and accept text. | [editing 481](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L481) |
| #8.2 | **Partial** | Confirm each shortcut creates the intended editable block and that undo restores the prior text. | Undo restores the heading prefix. Repeat undo for both list markers and check the original text. | [editing 481](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L481) · [editing 518](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L518) |
| #8.3 | **Notion** | Compare the workflow with Notion. Record whether it matches, comes close or falls short, with steps to reproduce any meaningful difference. | Type heading, bullet and numbered prefixes. Undo each once and compare text and cursor position. | Compare live |

### [#9](https://github.com/WEELO-Factory/wp-mem/issues/9) Actions on individual blocks

Catalog 042 · Verify · [Notion reference](https://www.notion.com/product/all-features#feature-5ZLWe2TEnkDhKJY0Xn3M7x) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L86)

5 unit tests in [editing.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/editing.test.mjs#L591) · 2 browser tests in [editing 554](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L554), [editing 594](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L594)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #9.1 | **Partial** | Use the block menu on a paragraph, a list and a media block. Copy, paste and duplicate each one. | The UI duplicates a paragraph and copies a list. Exercise all three actions on each type, including media. | [editing 554](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L554) · [editing 594](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L594) · [API blocks 234](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/blocks.php#L234) |
| #9.2 | **Partial** | Move and delete the copies. Confirm the original content, formatting and neighboring blocks remain intact. | The test moves a paragraph and deletes a scratch note. Move and remove each copy and check the originals, media and neighbors. | [editing 554](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L554) · [editing 594](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L594) |
| #9.3 | **Notion** | Compare the workflow with Notion. Record whether it matches, comes close or falls short, with steps to reproduce any meaningful difference. | Repeat copy, paste, duplicate, move and delete on paragraph, list and media blocks. Compare retained formatting and placement. | Compare live |

### [#10](https://github.com/WEELO-Factory/wp-mem/issues/10) Convert one block type to another

Catalog 305 · Verify · [Notion reference](https://www.notion.com/product/all-features#feature-3eC9E7VjaMF6hhsmdLVYAr) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L87)

4 unit tests in [editing.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/editing.test.mjs#L744) · 4 browser tests in [editing 633](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L633), [editing 670](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L670), [editing 709](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L709), [editing 725](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L725)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #10.1 | **Covered** | Convert a paragraph containing a link to a heading and back, then try a supported list transformation. | A linked paragraph converts to a heading and back. A list converts to a checklist. | [editing 633](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L633) · [editing 670](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L670) |
| #10.2 | **Covered** | Check that content, link targets and item order survive. Record whether converting a list to a checklist is available. | Checklist conversion is available. The saved item order, text and destination survive both transformations. | [editing 633](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L633) · [editing 670](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L670) |
| #10.3 | **Notion** | Compare the workflow with Notion. Record whether it matches, comes close or falls short, with steps to reproduce any meaningful difference. | Convert a linked paragraph twice and a list to tasks. Compare available conversions, labels, links and order. | Compare live |

### [#11](https://github.com/WEELO-Factory/wp-mem/issues/11) Drag blocks into a new order

Catalog 043 · Verify · [Notion reference](https://www.notion.com/product/all-features#feature-347kM8DMFXq7qqUiwueq8M) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L88)

4 unit tests in [editing.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/editing.test.mjs#L847) · 2 browser tests in [editing 744](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L744), [editing 800](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L800)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #11.1 | **Partial** | Move a paragraph above a heading and a list below an image. Try the canvas and List View. | Canvas drag moves a paragraph above a heading. List View moves a list past a paragraph. Add the requested image as the drop target. | [editing 744](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L744) · [editing 800](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L800) |
| #11.2 | **Covered** | Save and reopen the page. Check the reading order, block contents and nesting against the intended arrangement. | The saved reading view checks top-level order, item text and the nested disclosure contents after both kinds of drag. | [editing 744](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L744) · [editing 800](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/editing.spec.mjs#L800) |
| #11.3 | **Notion** | Compare the workflow with Notion. Record whether it matches, comes close or falls short, with steps to reproduce any meaningful difference. | Drag a paragraph above a heading and a list below an image. Compare the drop targets, nesting and saved reading order. | Compare live |

### [#12](https://github.com/WEELO-Factory/wp-mem/issues/12) Select several blocks together

Catalog 193 · Verify · [Notion reference](https://www.notion.com/product/all-features#feature-4Tzivxz7q39l3lY3kJq8MX) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L89)

4 unit tests in [content.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/content.test.mjs#L14) · 3 browser tests in [content 69](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L69), [content 118](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L118), [content 134](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L134)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #12.1 | **Partial** | Select a contiguous section containing a heading, paragraphs and a list, then move it as one unit. | The unit range includes a list. Extend the two-block browser selection to a heading, paragraphs and list and assert one move. | [content 69](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L69) · [unit 14](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/content.test.mjs#L14) · [API blocks 390](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/blocks.php#L390) |
| #12.2 | **Covered** | Duplicate and remove the selected section. Check that the relative order and surrounding content are preserved. | Duplication preserves both copies in sequence. Deleting a selection leaves the intro and closing blocks in place. | [content 118](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L118) · [content 134](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L134) · [unit 28](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/content.test.mjs#L28) · [unit 45](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/content.test.mjs#L45) |
| #12.3 | **Notion** | Compare the workflow with Notion. Record whether it matches, comes close or falls short, with steps to reproduce any meaningful difference. | Move and duplicate a mixed block range in each editor. Compare selection, order, nesting and untouched neighbors. | Compare live |

### [#13](https://github.com/WEELO-Factory/wp-mem/issues/13) Formatted code snippets

Catalog 060 · Verify · [Notion reference](https://www.notion.com/product/all-features#feature-4Xzh3dovzb1TbTJyJOLiOM) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L90)

4 unit tests in [content.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/content.test.mjs#L68) · 2 browser tests in [content 155](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L155), [content 189](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L189)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #13.1 | **Partial** | Paste a multiline code sample with indentation, blank lines, angle brackets and ampersands into a Code block. | The exact multiline sample survives direct text insertion. Exercise an actual clipboard paste, which uses a separate editor path. | [content 155](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L155) |
| #13.2 | **Partial** | Save and reopen the page. Copy the displayed code into a plain-text editor and compare it with the original sample. | Whitespace and literal markup match in the saved DOM. Copy the rendered code to a plain-text field and compare the clipboard bytes. | [content 155](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L155) · [content 189](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L189) |
| #13.3 | **Notion** | Compare the workflow with Notion. Record whether it matches, comes close or falls short, with steps to reproduce any meaningful difference. | Paste the same sample and copy it out to plain text. Compare indentation, blank lines, symbols and clipboard output. | Compare live |

### [#14](https://github.com/WEELO-Factory/wp-mem/issues/14) Simple grids inside documents

Catalog 291 · Verify · [Notion reference](https://www.notion.com/product/all-features#feature-1XrtH0LUMB1SRqfgiTacR5) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L91)

4 unit tests in [content.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/content.test.mjs#L105) · 2 browser tests in [content 215](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L215), [content 266](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L266)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #14.1 | **Partial** | Create a comparison table with a header, several rows and a footer. Insert and remove a row and a column. | Browser coverage creates the table, inserts a row and drops a column. Exercise row deletion and column insertion in Gutenberg as well. | [content 215](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L215) · [content 266](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L266) · [unit 135](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/content.test.mjs#L135) · [unit 162](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/content.test.mjs#L162) · [API blocks 508](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/blocks.php#L508) |
| #14.2 | **Partial** | Save and reopen the document. Confirm the remaining values still line up with their headings in the editor and reading view. | The rendered header, body and footer line up. Reopen the edited table in Gutenberg and assert each remaining column there too. | [content 266](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L266) |
| #14.3 | **Notion** | Compare the workflow with Notion. Record whether it matches, comes close or falls short, with steps to reproduce any meaningful difference. | Insert and delete a row and column in a comparison table. Compare the header, footer and remaining cell alignment. | Compare live |

### [#15](https://github.com/WEELO-Factory/wp-mem/issues/15) Attach files to pages

Catalog 124 · Verify · [Notion reference](https://www.notion.com/product/all-features#feature-26wR4pMCqoPdhXmZMKyFdy) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L92)

4 unit tests in [content.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/content.test.mjs#L220) · 2 browser tests in [content 323](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L323), [content 362](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L362)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #15.1 | **Covered** | Attach a new file to a page and insert another file from the Media Library. | File blocks accept both a fresh upload and a library item without creating a duplicate media entry. | [content 323](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L323) · [content 362](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L362) |
| #15.2 | **Partial** | Open the page as an intended reader. Download each attachment and compare its name and contents with the original. | Uploaded PDF bytes and the reused URL are checked separately. Download both as the intended reader and compare both filenames and contents. | [content 323](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L323) · [content 362](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L362) · [API content 131](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/content.php#L131) |
| #15.3 | **Notion** | Compare the workflow with Notion. Record whether it matches, comes close or falls short, with steps to reproduce any meaningful difference. | Upload a file and reuse a second one. Compare the steps and the downloads available to the same reader role. | Compare live |

### [#16](https://github.com/WEELO-Factory/wp-mem/issues/16) Display images, files, audio and video in the page

Catalog 178 · Verify · [Notion reference](https://www.notion.com/product/all-features#feature-dwSyV7DzJSAFjCYZLoewl) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L93)

3 unit tests in [content.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/content.test.mjs#L415) · 4 browser tests in [content 400](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L400), [content 482](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L482), [content 502](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L502), [abilities 62](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/abilities.spec.mjs#L62)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #16.1 | **Partial** | Add an image, a gallery, a PDF or file, an audio clip and a video between paragraphs. | All five media types open through the agent path. Surround the full set with text and verify the saved block order in one document. | [content 400](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L400) · [content 482](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L482) · [content 502](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L502) · [abilities 62](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/abilities.spec.mjs#L62) · [API content 490](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/content.php#L490) |
| #16.2 | **Covered** | Open the saved page as a reader. Check image display, file access, PDF preview where supported and playback controls for both clips. | Images load, both players expose controls and metadata, the public PDF embeds, and the workspace download succeeds. | [content 400](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L400) · [content 482](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L482) · [content 502](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L502) |
| #16.3 | **Notion** | Compare the workflow with Notion. Record whether it matches, comes close or falls short, with steps to reproduce any meaningful difference. | Open the same mixed-media document. Compare gallery order, PDF handling, fallback download and playback controls. | Compare live |

### [#17](https://github.com/WEELO-Factory/wp-mem/issues/17) Keyboard navigation and editing commands

Catalog 157 · Verify · [Notion reference](https://www.notion.com/product/all-features#feature-5SMagZZwiKlA1X9664oM89) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L94)

4 unit tests in [content.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/content.test.mjs#L568) · 2 browser tests in [content 546](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L546), [content 594](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L594)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #17.1 | **Partial** | Without a mouse, navigate between the canvas and editor controls, insert a block, select text and apply formatting. | Keyboard editing and region navigation work after a click. Start outside the canvas and complete the entire sequence without clicking. | [content 546](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L546) · [content 594](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L594) |
| #17.2 | **Hands-on** | Move between blocks, undo an edit and save. Check that focus stays visible and returns predictably after menus close. | Move, undo, save and Escape run. Track the visible focus indicator and exact return target as each menu closes. | [content 546](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L546) · [content 594](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L594) |
| #17.3 | **Notion** | Compare the workflow with Notion. Record whether it matches, comes close or falls short, with steps to reproduce any meaningful difference. | Complete the same editing task without a mouse. Compare keystrokes, visible focus, menu dismissal and return to the text. | Compare live |

### [#18](https://github.com/WEELO-Factory/wp-mem/issues/18) High-contrast reading and editing

Catalog 073 · Extend · [Notion reference](https://www.notion.com/product/all-features#feature-21xJ1krZncDc1SUo5jD3QR) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L95)

5 unit tests in [content.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/content.test.mjs#L702) · 3 browser tests in [content 637](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L637), [content 709](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L709), [content 737](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L737)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #18.1 | **Partial** | Enable system high contrast or forced colors and open the same page in the editor and reading view. | The plugin preference reaches both views. Emulate system contrast or forced colors in the editor iframe as well as the reader. | [content 637](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L637) · [content 709](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L709) |
| #18.2 | **Hands-on** | Confirm that text, links, selected content, focus indicators, menus and controls remain distinguishable in both views. | Text and link styles are sampled. Inspect selection, focus rings, menus and controls against real high-contrast backgrounds in both views. | [content 637](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L637) · [content 709](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L709) |
| #18.3 | **Partial** | Turn high contrast off and confirm the standard appearance returns without changing saved content. | Disabling removes the class and preserves raw content. Compare computed colors with the initial baseline in both views. | [content 637](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L637) |

### [#19](https://github.com/WEELO-Factory/wp-mem/issues/19) Reusable page templates

Catalog 299 · Verify · [Notion reference](https://www.notion.com/product/all-features#feature-292gTpWLpfMaIB4C8HxnpR) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L96)

4 unit tests in [content.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/content.test.mjs#L850) · 2 browser tests in [content 764](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L764), [content 834](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L834)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #19.1 | **Covered** | Save a meeting agenda as an unsynced pattern and use it to start two separate pages. | The editor saves an unsynced agenda pattern and inserts it into two separate pages. | [content 764](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L764) |
| #19.2 | **Partial** | Change one agenda, then reopen the other page and insert the pattern again. Confirm the original structure and placeholder text remain unchanged. | The second page keeps the placeholder after the first changes. Reopen it and reinsert the pattern, then compare the complete block structure. | [content 764](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L764) · [content 834](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/content.spec.mjs#L834) · [unit 959](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/content.test.mjs#L959) · [API content 747](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/content.php#L747) |
| #19.3 | **Notion** | Compare the workflow with Notion. Record whether it matches, comes close or falls short, with steps to reproduce any meaningful difference. | Generate two agendas from one reusable starting point. Compare how an edit affects the sibling and future copies. | Compare live |

[Back to the audit summary](README.md) · [Writing](writing.md) · [Pages](pages.md) · [Databases](databases.md) · [Collaboration](collaboration.md) · [Portability](portability.md)
