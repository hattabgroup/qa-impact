About Laravel:
- A `route` entry point is one URL: its id holds the HTTP method and the URI, such as `ep:route:POST:/orders/{order}`, and `handler` is the controller method or closure that answers it, or a middleware it runs. A `route_group` entry point is a middleware group, such as `web` or `api`: a change there affects every route in the group, so test a few representative routes of each kind, not all of them.
- Routes under `api/` are usually called by an API client with a token; the others by a browser with a session.
- A step of kind `form request` means the route validates and authorizes its input in a form request: a change to its rules changes which input is accepted, so test missing and invalid fields; a change to its `authorize()` changes who may submit.
- A step of kind `route binding` means a URI parameter such as `{order}` loads a record: test a record that doesn't exist and one that belongs to another user.
- A change to a middleware's `handle()` affects who may call the route and what happens before and after it: test without signing in, without the permission and, for rate limits, over the limit.
