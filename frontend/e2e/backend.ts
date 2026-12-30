import path from 'node:path'

export const backend = path.resolve(process.env.E2E_BACKEND ?? '../backend')
