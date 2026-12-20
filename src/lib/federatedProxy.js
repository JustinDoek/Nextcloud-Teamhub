/**
 * v4.22.16 (DESIGN §2.325) — calls on a team another server owns go to that
 * server, through this server's proxy.
 *
 * The modules of a federated team keep their data on the owning server. Every
 * component already calls `/apps/teamhub/api/v1/teams/{teamId}/…` (and, for a
 * message or a comment, `/api/v1/messages/{id}/…`), so instead of teaching
 * three hundred call sites about federation, one axios request interceptor
 * rewrites those calls to
 * `/apps/teamhub/api/v1/federated-teams/{teamId}/proxy/<the same path>`.
 * The proxy forwards them, signed, to the owner, which runs them as this
 * person against its own permission checks.
 *
 * Which calls: a call whose URL names a team this server knows to be remote,
 * and, while such a team is open, a call that matches a route in
 * `appinfo/federation-routes.json` without naming a team (comments,
 * reactions, poll votes: the owner checks them against the message's team).
 * Everything else stays on this server. A call that names a remote team but
 * is not in the allowlist still goes to the proxy, which refuses it with 403
 * rather than letting a local route answer for a team whose data is not here.
 */
import federation from '../../appinfo/federation-routes.json'

const APP_PREFIX = '/apps/teamhub/'
const TEAM_PATH = /^api\/v1\/teams\/([^/?#]+)(?:[/?#]|$)/

/**
 * v4.22.19 (DESIGN §2.327) - the reads that stay on this server for a team
 * another server owns: the team's Talk, Deck, Files and Calendar reach this
 * person through each app's own federation, as copies here, and this server
 * reads those copies (RemoteTeamResourceService). The path after the team id.
 */
const LOCAL_TEAM_READS = /^(?:resources|shared-resources|calendar\/events(?:\/range)?|files\/(?:recent|favorites|shared))$/

/**
 * Does this call on a remote team read its copies on this server?
 *
 * @param {string} method the HTTP verb
 * @param {string} rest the path after `api/v1/teams/{teamId}/`, without the query
 * @return {boolean}
 */
export function isLocalTeamRead(method, rest) {
    return String(method || 'get').toUpperCase() === 'GET' && LOCAL_TEAM_READS.test(rest)
}

/**
 * A route's URL as a regular expression over the path after `/apps/teamhub`.
 *
 * @param {{url: string, requirements?: Object<string, string>}} route the allowlist entry
 * @return {RegExp}
 */
function routePattern(route) {
    const escaped = route.url.replace(/^\//, '').replace(/[.*+?^${}()|[\]\\]/g, m => (m === '{' || m === '}') ? m : '\\' + m)
    const source = escaped.replace(/\{(\w+)\}/g, (_, name) => `(${route.requirements?.[name] ?? '[^/]+'})`)
    return new RegExp('^' + source + '$')
}

const ROUTES = (federation.routes || []).map(route => ({ ...route, pattern: routePattern(route) }))

/**
 * Is this path (after `/apps/teamhub/`, without the query) a federated route
 * for this verb?
 *
 * @param {string} method the HTTP verb
 * @param {string} path e.g. `api/v1/messages/12/comments`
 * @return {boolean}
 */
export function isFederatedRoute(method, path) {
    const verb = String(method || 'get').toUpperCase()
    return ROUTES.some(route => route.verb === verb && route.pattern.test(path))
}

/**
 * The URL to call instead, or null to leave the call alone.
 *
 * @param {string} url the request URL as the component built it
 * @param {string} method the HTTP verb
 * @param {{remoteTeamIds: Set<string>, openRemoteTeamId: (string|null)}} state which teams are remote, and which one is open
 * @return {string|null}
 */
export function federatedUrl(url, method, { remoteTeamIds, openRemoteTeamId }) {
    if (typeof url !== 'string') {
        return null
    }
    const at = url.indexOf(APP_PREFIX)
    if (at === -1) {
        return null
    }
    const rest = url.slice(at + APP_PREFIX.length)
    if (rest.startsWith('api/v1/federated-teams/')) {
        return null
    }
    const path = rest.split(/[?#]/)[0]
    const base = url.slice(0, at) + APP_PREFIX + 'api/v1/federated-teams/'

    const teamMatch = TEAM_PATH.exec(rest)
    if (teamMatch) {
        const teamId = decodeURIComponent(teamMatch[1])
        if (isLocalTeamRead(method, path.slice(teamMatch[0].length))) {
            return null
        }
        return remoteTeamIds.has(teamId)
            ? base + encodeURIComponent(teamId) + '/proxy/' + rest
            : null
    }

    if (openRemoteTeamId && isFederatedRoute(method, path)) {
        return base + encodeURIComponent(openRemoteTeamId) + '/proxy/' + rest
    }
    return null
}

/**
 * v4.22.17 - where this server serves the banner of a team another server
 * owns, as a path for `generateUrl()`, or null when the team has none.
 *
 * The owner's layout names its own banner route, which this server cannot
 * answer for a team it does not own, and an `<img>` never passes through the
 * axios interceptor. The owner's `v` (the stored file's version) is kept, so
 * a replaced banner is still a new URL.
 *
 * @param {string} teamId the team's id
 * @param {string|null} ownerUrl the banner URL from the owner's layout
 * @return {string|null}
 */
export function remoteBannerPath(teamId, ownerUrl) {
    if (typeof ownerUrl !== 'string' || ownerUrl === '' || !teamId) {
        return null
    }
    const query = ownerUrl.includes('?') ? ownerUrl.slice(ownerUrl.indexOf('?') + 1).split('#')[0] : ''
    const version = new URLSearchParams(query).get('v')
    const path = '/apps/teamhub/api/v1/federated-teams/' + encodeURIComponent(teamId) + '/banner'
    return version ? path + '?v=' + encodeURIComponent(version) : path
}

/**
 * Install the interceptor once, on the shared axios instance.
 *
 * @param {object} axios the `@nextcloud/axios` instance
 * @param {object} store the Vuex store (`teams`, `currentTeamId`)
 */
export function installFederatedProxy(axios, store) {
    axios.interceptors.request.use(config => {
        const teams = store.state.teams || []
        const remoteTeamIds = new Set(teams.filter(team => team.is_remote === true).map(team => team.id))
        if (remoteTeamIds.size === 0) {
            return config
        }
        const openRemoteTeamId = remoteTeamIds.has(store.state.currentTeamId) ? store.state.currentTeamId : null
        const rewritten = federatedUrl(config.url, config.method, { remoteTeamIds, openRemoteTeamId })
        if (rewritten !== null) {
            config.url = rewritten
        }
        return config
    })
}
