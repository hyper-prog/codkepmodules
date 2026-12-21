<?php
/*  CodKep llm - Large Language Model (LLM-Ai) helper module
 *
 *  Module name: llm
 *  Written by Peter Deak (C) hyper80@gmail.com , License GPLv2
 */

function hook_llm_boot()
{
    global $llm_tools;
    $llm_tools = [];
}

function hook_llm_init()
{

}

function hook_llm_required_sql_schema()
{
    $t = array();
    $t['llm_module_chat_table'] =
        [
            "tablename" => 'llmchat',
            "columns" => [
                'xid'      => 'SERIAL',
                'chatid'   => 'VARCHAR(32) NOT NULL',
                'cuserid'  => 'VARCHAR(32) NOT NULL',
                'ttype'    => 'VARCHAR(256) NOT NULL',
                'subid'    => 'VARCHAR(256)',
                'tm'       => 'TIMESTAMP',
                'arch'     => 'BOOLEAN DEFAULT FALSE',
                'txt'      => 'TEXT',
            ],
        ];
    return $t;
}

function register_llm_tool($name, $definition,$callback)
{
    global $llm_tools;
    $llm_tools[$name] = [
        'name' => $name,
        'definition' => $definition,
        'callback' => $callback
    ];
}

class AskLLM
{
    private $llm_server_url;
    private $messages_block;
    private $decoded_response;
    private $developer_instructions;
    private $model;
    private $api_key;
    private $temperature;
    private $max_tokens;
    private $max_history_length;
    private $options;
    private $last_chatid;

    public function __construct($server_url, $model = null, $api_key = null)
    {
        $this->llm_server_url = $server_url;
        $this->decoded_response = "";
        $this->developer_instructions = 'You are a helpful assistant.';
        $this->messages_block = [['role' => 'developer','content' => $this->developer_instructions]];
        $this->model = $model;
        $this->api_key = $api_key;
        $this->temperature = 0.6;
        $this->max_tokens = 16384;
        $this->max_history_length = 32;
        $this->options = [];
        $this->options['clean_toolresults'] = 'no';
        $this->last_chatid = '';
    }

    public function set_developer_instructions($devins)
    {
        $this->developer_instructions = $devins;
        foreach($this->messages_block as &$message)
        {
            if($message['role'] == 'developer')
            {
                $message['content'] = $this->developer_instructions;
            }
        }
    }

    public function set_temperature($temperature)
    {
        $this->temperature = $temperature;
    }

    public function set_max_tokens($max_tokens)
    {
        $this->max_tokens = $max_tokens;
    }

    public function set_options($option_name,$option_value)
    {
        $this->options[$option_name] = $option_value;
    }

    public function set_max_history_length($max_history_length)
    {
        $this->max_history_length = $max_history_length;
    }

    public function load_history()
    {
        $this->messages_block = $this->assemble_messages_block();
    }

    public function set_last_chatid($chatid)
    {
        $this->last_chatid = $chatid;
    }

    private function generate_chatid()
    {
        $chatid = date('ymdHis') . sprintf('%04d', rand(0, 9999));
        $this->last_chatid = $chatid;
        return $chatid;
    }

    private function assemble_messages_block()
    {
        global $user;

        $q = db_query('llmchat')
                ->get_a(['xid','chatid','ttype','tm','txt','subid'])
                ->cond_fv('cuserid',$user->login,'=')
                ->cond_fb('arch',['opposite' => true])
                ->sort('xid',['direction' => 'REVERSE'])
                ->length($this->max_history_length)
                ->execute_to_arrays();
        $q = array_reverse($q);

        while(count($q) > 0 && ($q[0]['ttype'] ?? null) === 'tool')
        {
            array_shift($q);
        }

        $messages_block = [];
        $messages_block[] = [
            'role' => 'developer',
            'content' => $this->developer_instructions,
        ];

        $last_role = '';
        foreach($q as $qmsg)
        {
            $block = [
                'role' => $qmsg['ttype'],
                'content' => $qmsg['txt'],
            ];

            $this->last_chatid = $qmsg['chatid'];

            $last_role = $block['role'];

            if($block['role'] == 'assistant_toolcall')
            {
                $block['role'] = 'assistant';
                $block['tool_calls'] = unserialize($block['content']);
                $block['content'] = null;
            }

            if($block['role'] == 'tool')
            {
                $block['tool_call_id'] = $qmsg['subid'];
                $block['content'] = $qmsg['txt'];
            }

            $messages_block[] = $block;
        }

        if($last_role == 'user')
        {
            //Clean up tool results from the text to save context
            if($this->options['clean_toolresults'] == 'yes')
            {
                $q = db_update('llmchat')
                        ->set_fv('txt','{"truncated": true,"reason": "context_reduction","tool_result_removed": true}')
                        ->cond_fv('ttype','tool','=')
                        ->cond_fv('cuserid',$user->login,'=')
                        ->execute();
            }
        }

        if($this->last_chatid == '')
        {
            $this->last_chatid = $this->generate_chatid();
        }

        return $messages_block;
    }

    private function assemble_llm_json()
    {
        global $llm_tools;

        $data = [
            'messages' => $this->messages_block,
            'temperature' => $this->temperature,
            'max_tokens' => $this->max_tokens,
        ];

        if($this->model !== null && $this->model !== '')
        {
            $data['model'] = $this->model;
        }

        if(!empty($llm_tools))
        {
            $data['tools'] = [];
            foreach($llm_tools as $tool) {
                $data['tools'][] = $tool['definition'];
            }
        }

        if(isset($this->options['enable_thinking_kwargs_top']))
        {
            $data["chat_template_kwargs"] = [
                "enable_thinking" =>
                    $this->options['enable_thinking_kwargs_top'] == 'true' ? true : false
            ];
        }

        if(isset($this->options['enable_thinking_kwargs_extrab']))
        {
            $data["extra_body"] = [
                "chat_template_kwargs" => [
                    "enable_thinking" =>
                        $this->options['enable_thinking_kwargs_extrab'] == 'true' ? true : false
                ]
            ];
        }

        return $data;
    }

    public function append_user_request($usrtext)
    {
        global $user;
        $this->messages_block[] = [
            'role' => 'user',
            'content' => $usrtext,
        ];

        if($this->last_chatid == '')
        {
            $this->last_chatid = $this->generate_chatid();
        }

        db_insert('llmchat')
            ->set_fv_a(['ttype' => 'user',
                        'txt' => $usrtext,
                        'cuserid' => $user->login,
                        'chatid' => $this->last_chatid])
            ->set_fe('tm','now()')
            ->execute();
        d1('***** AI Chat (' . $user->login . '): ' . $usrtext);
    }

    public function call_llm_server()
    {
        $data = $this->assemble_llm_json();
        $request_body = json_encode($data, JSON_UNESCAPED_UNICODE);
        if($request_body === false)
        {
            d1('LLM request JSON encoding failed: ' . json_last_error_msg());
            return "ERROR:NOT-AVAILABLE";
        }

        //d1('======== SEND TO LLM SERVER ======================');
        //d1($data);
        //d1('======================================================');

        $ch = curl_init($this->llm_server_url . '/v1/chat/completions');
        $headers = ['Content-Type: application/json'];
        if($this->api_key !== null && $this->api_key !== '')
        {
            $headers[] = 'Authorization: Bearer ' . $this->api_key;
        }
        curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT => 180,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_POSTFIELDS => $request_body
            ]);
        $response = curl_exec($ch);
        $curl_error = curl_error($ch);
        $http_status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if($response === false)
        {
            d1('LLM request failed: ' . $curl_error);
            return "ERROR:NOT-AVAILABLE";
        }
        if($http_status < 200 || $http_status >= 300)
        {
            d1('LLM server returned HTTP ' . $http_status . ': ' . $response);
            return "ERROR:NOT-AVAILABLE";
        }

        $this->decoded_response = json_decode($response, true);
        if(!is_array($this->decoded_response))
        {
            d1('LLM server returned invalid JSON: ' . json_last_error_msg());
            return "ERROR:NOT-AVAILABLE";
        }

        //d1('======== RESPONSE FROM LLM SERVER ======================');
        //d1($this->decoded_response);
        //d1('======================================================');

        return $this->handle_llm_server_response();
    }

    public function embed_text(string $text): array
    {
        $payload = ['input' => $text];
        if($this->model !== null && $this->model !== '')
        {
            $payload['model'] = $this->model;
        }
        $request_body = json_encode($payload, JSON_UNESCAPED_UNICODE);
        if($request_body === false)
        {
            throw new Exception('Embedding request JSON encoding failed: ' . json_last_error_msg());
        }

        $ch = curl_init( $this->llm_server_url . '/v1/embeddings');
        $headers = ['Content-Type: application/json'];
        if($this->api_key !== null && $this->api_key !== '')
        {
            $headers[] = 'Authorization: Bearer ' . $this->api_key;
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_POSTFIELDS     => $request_body
        ]);

        $response = curl_exec($ch);
        $curl_error = curl_error($ch);
        $http_status = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($response === false)
        {
            curl_close($ch);
            throw new Exception(
                'Embedding API error: ' . $curl_error
            );
        }

        curl_close($ch);

        if($http_status < 200 || $http_status >= 300)
        {
            throw new Exception('Embedding API returned HTTP ' . $http_status . ': ' . $response);
        }

        $json = json_decode($response, true);

        if( !is_array($json) ||
            !isset($json['data']) ||
            !is_array($json['data']) ||
            !isset($json['data'][0]) ||
            !is_array($json['data'][0]) ||
            !isset($json['data'][0]['embedding']) ||
            !is_array($json['data'][0]['embedding']) )
        {
            throw new Exception(
                'Not valid embedding response: ' . $response
            );
        }

        return $json['data'][0]['embedding'];
    }

    private function handle_llm_server_response()
    {
        $choices = $this->decoded_response['choices'] ?? null;
        if(!is_array($choices) || !isset($choices[0]) || !is_array($choices[0]))
        {
            return "ERROR:NOT-AVAILABLE";
        }
        $finish_reason = $choices[0]['finish_reason'] ?? null;
        $message = $choices[0]['message'] ?? null;
        if(!is_string($finish_reason) || !is_array($message))
        {
            return "ERROR:NOT-AVAILABLE";
        }

        if($finish_reason === 'length')
        {
            return "ERROR:TOO-LONG";
        }
        if($finish_reason === 'tool_calls')
        {
            $tool_calls = $message['tool_calls'] ?? null;
            if(!is_array($tool_calls))
            {
                return "ERROR:NOT-AVAILABLE";
            }
            $this->handle_tool_calls($tool_calls);
            $this->load_history();
            return $this->call_llm_server();
        }

        $response_text = $message['content'] ?? null;
        if(is_string($response_text))
        {
            global $user;
            $response_text = trim($response_text);

            db_insert('llmchat')
                ->set_fv_a(['ttype' => 'assistant',
                            'txt' => $response_text,
                            'cuserid' => $user->login,
                            'chatid' => $this->last_chatid])
                ->set_fe('tm','now()')
                ->execute();

            return $response_text;
        }

        return "ERROR:NOT-AVAILABLE";
    }

    public function handle_tool_calls($decoded_toolcall_part,$no_db_action = false)
    {
        global $user;
        global $llm_tools;

        if(!$no_db_action)
        {
            db_insert('llmchat')
                ->set_fv_a(['ttype' => 'assistant_toolcall',
                            'txt' => serialize($decoded_toolcall_part),
                            'cuserid' => $user->login,
                            'chatid' => $this->last_chatid])
                ->set_fe('tm','now()')
                ->execute();
        }

        foreach($decoded_toolcall_part as $tool_call)
        {
            $tool_name = $tool_call['function']['name'] ?? null;
            $result = null;

            if(($tool_call['type'] ?? null) === 'function')
            {
                $tool_args = $tool_call['function']['arguments'] ?? '{}';
                $result = "";
                d1('***TOOL CALL***: '.($tool_name ?? '(missing name)'));

                if(isset($llm_tools[$tool_name]))
                {
                    $callback = $llm_tools[$tool_name]['callback'];
                    if(is_callable($callback))
                    {
                        $result = call_user_func($callback, json_decode($tool_args,true));
                    }
                }
                else
                {
                    $result = [
                        'error' => 'unsupported_tool_call',
                        'tool_name' => $tool_name,
                    ];
                }

                if($result === "")
                {
                    $result = [
                        'error' => 'empty_tool_result',
                        'tool_name' => $tool_name,
                    ];
                }
            }
            else
            {
                $result = [
                    'error' => 'unsupported_tool_call_type',
                    'tool_type' => $tool_call['type'] ?? null,
                ];
            }

            if(!$no_db_action)
            {
                db_insert('llmchat')
                    ->set_fv_a(['ttype' => 'tool',
                                'subid' => $tool_call['id'],
                                'txt' => json_encode($result,JSON_UNESCAPED_UNICODE),
                                'cuserid' => $user->login,
                                'chatid' => $this->last_chatid
                            ])
                    ->set_fe('tm','now()')
                    ->execute();
            }
        }
        return $result;
    }

    public function reset_chat()
    {
        global $user;
        db_update('llmchat')
            ->set_fe('arch','true')
            ->cond_fv('cuserid',$user->login,'=')
            ->cond_fb('arch',['opposite' => true])
            ->execute();
        $this->last_chatid = '';
    }

    public function get_last_message_timestamp()
    {
        global $user;
        $tm = db_query('llmchat')
                ->get('tm')
                ->cond_fv('cuserid', $user->login, '=')
                ->sort('tm',['direction' => 'REVERSE'])
                ->length(1)
                ->execute_to_single();

        return $tm ?? null;
    }
}

class Qdrant_VectorDB
{
    private $vectordb_url;
    private $vectordb_collection;
    private $vectordb_collection_vectorname;
    private $embedding_function;

    public function __construct($url)
    {
        $this->vectordb_url = $url;
        $this->vectordb_collection = 'default_collection';
        $this->vectordb_collection_vectorname = 'default_vectorname';
        $this->embedding_function = '';
    }

    public function set_collection($collection, $vectorname)
    {
        $this->vectordb_collection = $collection;
        $this->vectordb_collection_vectorname = $vectorname;
    }

    public function set_embedding_function($function)
    {
        $this->embedding_function = $function;
    }

    public function text_to_uuid(string $text): string
    {
        $hash = md5($text);

        return sprintf(
            '%08s-%04s-4%03s-%s%03s-%012s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            substr($hash, 13, 3),
            ['8','9','a','b'][hexdec($hash[16]) % 4],
            substr($hash, 17, 3),
            substr($hash, 20, 12)
        );
    }

    public function xpld_text(string $text): array
    {
        $parts = explode(':', $text, 2);
        return [
            'id' => $parts[0] ?? '',
            'text' => $parts[1] ?? ''
        ];
    }

    public function put(string $id,string $text_to_vect, string|null $text_payload = null): bool
    {
        if (empty($this->embedding_function))
        {
            throw new Exception('Embedding function is not set.');
        }
        $vector = call_user_func($this->embedding_function, $text_to_vect);

        $payloadtext = $text_payload ?? $text_to_vect;

        $payload = [
            'points' => [[
                'id'      => $this->text_to_uuid($id),
                'vector'  => [
                    $this->vectordb_collection_vectorname => $vector,
                ],
                'payload' => [ 'text' => $id . ':' . $payloadtext ],
            ]]
        ];

        $ch = curl_init($this->vectordb_url . '/collections/' . $this->vectordb_collection . '/points' );

        curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST  => 'PUT',
                CURLOPT_HTTPHEADER     => [
                    'Content-Type: application/json'
            ],
            CURLOPT_POSTFIELDS     => json_encode($payload)
        ]);

        $response = curl_exec($ch);

        //d1('PUT VectorDB response: ');
        //d1($response);

        if ($response === false)
        {
            $error = curl_error($ch);
            curl_close($ch);
            throw new Exception($error);
        }

        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $json = json_decode($response, true);
        if ($http_code < 200 || $http_code >= 300 || ($json['status'] ?? null) === 'error')
        {
            throw new Exception('Qdrant upsert hiba: ' . $response);
        }
        return true;
    }

    public function get(string $id): ?array
    {
        $ch = curl_init($this->vectordb_url . '/collections/' . $this->vectordb_collection . '/points/' . $id );

        curl_setopt_array($ch, [ CURLOPT_RETURNTRANSFER => true ]);
        $response = curl_exec($ch);

        if($response === false)
        {
            throw new Exception(curl_error($ch));
        }

        curl_close($ch);

        $json = json_decode($response, true);

        if(empty($json['result']))
        {
            return ['found' => false, 'id'   => '', 'text' => ''];
        }

        $xpld = $this->xpld_text($json['result']['payload']['text'] ?? '');
        return [
            'found' => true,
            'dbid' => $json['result']['id'],
            'id'   => $xpld['id'] ?? '',
            'text' => $xpld['text'] ?? ''
        ];
    }

    function search(string $plaintext,int $limit = 5): array
    {
        if (empty($this->embedding_function))
        {
            throw new Exception('Embedding function is not set.');
        }
        $vector = call_user_func($this->embedding_function, $plaintext);

        $payload = [
            'query' => $vector,
            'using' => $this->vectordb_collection_vectorname,
            'limit' => $limit,
            'with_payload' => true
        ];

        $ch = curl_init($this->vectordb_url . '/collections/' . $this->vectordb_collection . '/points/query');

        curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_HTTPHEADER     => [
                    'Content-Type: application/json'
            ],
            CURLOPT_POSTFIELDS     => json_encode($payload)
        ]);

        $response = curl_exec($ch);

        if($response === false)
        {
            $error = curl_error($ch);
            curl_close($ch);
            throw new Exception($error);
        }

        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $json = json_decode($response, true);

        if ($http_code < 200 || $http_code >= 300 || ($json['status'] ?? null) === 'error')
        {
            throw new Exception('Qdrant search error: ' . $response);
        }

        $result = [];

        foreach ($json['result']['points'] ?? [] as $row)
        {
            $xpld = $this->xpld_text($row['payload']['text'] ?? '');
            $result[] = [
                'dbid'    => $row['id'],
                'score' => $row['score'],
                'id'    => $xpld['id'] ?? '',
                'text'  => $xpld['text'] ?? ''
            ];
        }
        return $result;
    }
}

function cosine_similarity(array $a, array $b): float
{
    $dot = 0.0;
    $normA = 0.0;
    $normB = 0.0;

    $count = count($a);

    for ($i = 0; $i < $count; $i++) {
        $dot   += $a[$i] * $b[$i];
        $normA += $a[$i] * $a[$i];
        $normB += $b[$i] * $b[$i];
    }

    return $dot / (sqrt($normA) * sqrt($normB));
}

function hook_llm_documentation($section)
{
    $docs = [];
    if($section == "codkep")
    {
        $docs[] = [
            'llm' => [
                'path' => codkep_get_path('llm','server') . '/llm.mdoc',
                'index' => false ,
                'imagepath' => codkep_get_path('llm','web') .'/docimages'
            ]
        ];
    }
    return $docs;
}
