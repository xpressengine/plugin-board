import { copyFile, readdir } from 'node:fs/promises'
import { join } from 'node:path'

const output = 'assets/js'
const source = join(output, 'src')
for (const file of await readdir(source)) {
  if (file.endsWith('.js')) await copyFile(join(source, file), join(output, file))
}
