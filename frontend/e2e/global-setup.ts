import { execSync } from 'node:child_process'
import path from 'node:path'

/**
 * Rebuilds the hrms_e2e database with the fake data of backend/database/seeders/E2eSeeder.php before the run. The backend command
 * refuses any database whose name does not end in _e2e. E2E_COMPOSE_PROJECT names the compose project of the e2e stack (-p).
 */
export default function globalSetup() {
  const project = process.env.E2E_COMPOSE_PROJECT ? ['-p', process.env.E2E_COMPOSE_PROJECT] : []
  const cmd = ['docker', 'compose', ...project, 'exec', '-T', 'app', 'php', 'artisan', 'e2e:reset'].join(' ')
  execSync(cmd, { cwd: path.resolve(import.meta.dirname, '../..'), stdio: 'inherit' })
}
