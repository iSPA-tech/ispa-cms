import { can, canRecord } from '@/hooks/useCan'

export const DRAFT = 'status_draft'

/** Handed in for review: not public, and its author cannot change it any more. */
export const PENDING = 'status_pending'

/** Without `post.update` an account writes drafts and hands them in; it never makes one public (PostController). */
export const mayPublishPosts = () => can('post', 'update')

/** The author of a draft edits it without `post.update` (PostPolicy::ownsDraft). */
export const mayEditPost = (post) =>
    canRecord('post.update', post, {
        owner: (record) => record?.status === DRAFT,
    })

/** The statuses this account may give a post, as options of a radio group. */
export const postStatusOptions = (enumerates) =>
    (enumerates || [])
        .filter(
            (s) =>
                s.type === 'status' &&
                (mayPublishPosts() || [DRAFT, PENDING].includes(s.enum_key))
        )
        .map((s) => ({ label: s.name, value: s.enum_key }))
