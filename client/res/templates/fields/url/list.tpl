{{#if value}}
    {{#if url}}
	<a
        href="{{url}}"
        target="_blank"
        title="{{value}}"
        rel="noopener noreferrer"
        class="text-default"
    >{{value}}</a>
    {{else}}
    <span title="{{value}}" class="text-default">{{value}}</span>
    {{/if}}
{{/if}}
