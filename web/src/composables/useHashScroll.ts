import { nextTick } from 'vue'

/**
 * Scrolls to the section with the given id when the page was opened at its anchor (e.g. a link from an e-mail to
 * /admin/settings#envelope-notice). Call it once the section's data is loaded, so it has its final height.
 */
export async function scrollToHashSection(id: string): Promise<void> {
  if (window.location.hash !== `#${id}`) return
  await nextTick()
  document.getElementById(id)?.scrollIntoView()
}
