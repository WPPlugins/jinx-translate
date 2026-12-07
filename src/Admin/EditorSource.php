<?php

  namespace Jinx\Translate\Admin;

  /**
   * A data source for the shared translation editor (strings, content, …)
   */
  interface EditorSource
  {

    /**
     * Whether the current user may edit translations for this request
     */
    public function editorCan(array $request);

    /**
     * Source language slug for this request
     */
    public function editorSourceLang(array $request);

    /**
     * @return array|\WP_Error [ 'items' => [ [ id, source, translation, context, status, html ] ], 'total' => int, 'pages' => int ]
     */
    public function editorLoad(array $request);

    /**
     * @param array $translations [ id => text ]
     * @return array|\WP_Error [ 'message' => string, … ]
     */
    public function editorSave(array $request, array $translations);

    /**
     * Extra arguments for the machine translator (type, domain, title, …)
     */
    public function editorAiArgs(array $request);
  }
