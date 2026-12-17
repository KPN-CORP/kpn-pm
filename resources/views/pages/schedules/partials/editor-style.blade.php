{{-- Style editor Messages (Quill), dipakai halaman create & edit schedule --}}
<style>
    #scheduleForm .message-editor {
        border: 1px solid var(--ct-border-color);
        border-radius: .25rem;
        background-color: var(--ct-secondary-bg);
        overflow: hidden;
        transition: border-color .15s ease-in-out, box-shadow .15s ease-in-out;
    }

    #scheduleForm .message-editor:focus-within {
        border-color: var(--ct-primary);
        box-shadow: 0 0 0 .15rem rgba(var(--ct-primary-rgb), .15);
    }

    #scheduleForm .message-editor .ql-toolbar.ql-snow {
        border: 0;
        border-bottom: 1px solid var(--ct-border-color);
        border-radius: 0;
        background-color: var(--ct-light);
        padding: .5rem .75rem;
    }

    #scheduleForm .message-editor .ql-container.ql-snow {
        border: 0;
        height: auto;
        font-family: inherit;
        font-size: inherit;
    }

    #scheduleForm .message-editor .ql-editor {
        height: auto;
        min-height: 200px;
        max-height: 420px;
        overflow-y: auto;
        padding: .875rem 1rem;
        line-height: 1.6;
    }

    #scheduleForm .message-editor .ql-editor.ql-blank::before {
        left: 1rem;
        right: 1rem;
        font-style: normal;
        color: var(--ct-secondary-color);
    }
</style>
