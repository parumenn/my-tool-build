
import React, { useState } from 'react';
import { FileType, Eye, Info, ShieldCheck, Zap } from 'lucide-react';
import DOMPurify from 'dompurify';

const MarkdownEditor: React.FC = () => {
  const [markdown, setMarkdown] = useState<string>('# Hello Markdown\n\n- Write markdown on the left\n- See preview on the right\n\n```javascript\nconsole.log("Hello");\n```');

  // MYT-14: パーサ出力をそのまま innerHTML に渡さず、HtmlEditor と
  // 同じ DOMPurify プロファイルでサニタイズしてから描画する
  const sanitizeHtml = (dirty: string) => {
    // @ts-ignore
    const sanitizer = typeof DOMPurify === 'function' ? DOMPurify(window) : DOMPurify;
    return sanitizer.sanitize(dirty, {
        ALLOWED_TAGS: ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'span', 'div', 'ul', 'ol', 'li', 'b', 'i', 'u', 'strong', 'em', 'br', 'hr', 'a', 'img', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'pre', 'code', 'blockquote', 'button', 'input', 'form', 'label', 'select', 'option'],
        ALLOWED_ATTR: ['class', 'style', 'href', 'src', 'alt', 'title', 'target', 'width', 'height', 'type', 'value', 'placeholder', 'checked', 'selected', 'disabled', 'readonly'],
    });
  };

  // Simple parser for demo
  const parseMarkdown = (text: string) => {
    return sanitizeHtml(text
      .replace(/^# (.*$)/gim, '<h1 class="text-3xl font-bold mb-4 border-b pb-2">$1</h1>')
      .replace(/^## (.*$)/gim, '<h2 class="text-2xl font-bold mb-3 border-b pb-1">$1</h2>')
      .replace(/^### (.*$)/gim, '<h3 class="text-xl font-bold mb-2">$1</h3>')
      .replace(/\*\*(.*)\*\*/gim, '<b>$1</b>')
      .replace(/\*(.*)\*/gim, '<i>$1</i>')
      .replace(/```([^`]+)```/gim, '<pre class="bg-gray-800 text-white p-4 rounded-lg my-4 overflow-x-auto"><code>$1</code></pre>')
      .replace(/`([^`]+)`/gim, '<code class="bg-gray-100 dark:bg-gray-700 px-1 rounded font-mono text-sm">$1</code>')
      .replace(/\n$/gim, '<br />')
      .replace(/^- (.*$)/gim, '<li class="ml-4 list-disc">$1</li>'));
  };

  return (
    <div className="max-w-6xl mx-auto space-y-10 pb-20">
      <div className="bg-white dark:bg-dark-lighter rounded-2xl p-6 shadow-sm border border-gray-100 dark:border-gray-700 flex flex-col h-[500px]">
        <h2 className="text-2xl font-bold text-gray-800 dark:text-white mb-6 flex items-center gap-2 shrink-0">
          <FileType className="text-slate-700 dark:text-slate-300" />
          Markdownエディタ
        </h2>

        <div className="flex-1 grid grid-cols-1 md:grid-cols-2 gap-6 overflow-hidden">
           <div className="flex flex-col h-full">
              <label className="font-bold text-gray-700 dark:text-gray-300 mb-2 block text-xs">Markdown Input</label>
              <textarea 
                value={markdown}
                onChange={(e) => setMarkdown(e.target.value)}
                className="flex-1 w-full p-4 rounded-xl border border-gray-300 dark:border-gray-600 bg-gray-50 dark:bg-gray-800 font-mono text-sm focus:ring-2 focus:ring-slate-400 dark:text-white resize-none"
              />
           </div>

           <div className="flex flex-col h-full">
              <label className="font-bold text-gray-700 dark:text-gray-300 mb-2 flex items-center gap-2 text-xs">
                 <Eye size={16} /> Live Preview
              </label>
              <div 
                 className="flex-1 w-full p-6 rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-dark text-gray-800 dark:text-gray-200 overflow-y-auto prose dark:prose-invert max-w-none"
                 dangerouslySetInnerHTML={{ __html: parseMarkdown(markdown) }}
              />
           </div>
        </div>
      </div>

      <article className="p-8 bg-white dark:bg-dark-lighter rounded-3xl border border-gray-100 dark:border-gray-700 prose dark:prose-invert max-w-none shadow-sm">
         <h2 className="text-xl font-black flex items-center gap-2 mb-6"><Info className="text-blue-500" />Markdown（マークダウン）エディタの魅力</h2>
         <div className="grid md:grid-cols-2 gap-8 text-sm leading-relaxed text-gray-600 dark:text-gray-300">
            <div>
               <h3 className="text-gray-800 dark:text-white font-bold mb-3 flex items-center gap-2"><Zap size={18} className="text-slate-700" />執筆をより効率的に、美しく</h3>
               <p>Markdownは、プレーンテキストだけで構造化された文書を書くための軽量マークアップ言語です。HTMLタグを意識することなく、記号を使って見出し、箇条書き、リンクなどを素早く記述できます。当エディタはライブプレビュー機能を備えているため、完成イメージを確認しながら快適に執筆活動が行えます。</p>
            </div>
            <div>
               <h3 className="text-gray-800 dark:text-white font-bold mb-3 flex items-center gap-2"><ShieldCheck size={18} className="text-slate-700" />エンジニアからライターまで</h3>
               <p>GitHub、Notion、各種ブログサービスなど、現代のWebライティング環境においてMarkdownは標準となっています。当ツールはブラウザ上で動作するため、外出先やログインできない環境でも即座に下書きを作成し、プレビューで確認することが可能です。入力データはローカルで処理されるため、機密情報の下書きにも適しています。</p>
            </div>
         </div>
      </article>
    </div>
  );
};

export default MarkdownEditor;
