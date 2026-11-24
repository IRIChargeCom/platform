#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
Pachin Codebase Bundler (Repomix-compatible format) - Ultra-Optimized Edition
Strictly includes only: database, central_api, hesabix, pachin_ui, pachin_agent (and root docs).
Strictly excludes:
- All CSS (.css) & JS (.js) files (bootstrap, jquery, etc.)
- All images (.png, .jpg, .jpeg, .gif, .ico, .svg)
- Binaries (.apk, .pdf, .docx, fonts, archives)
- All extra folders (wordpress, app, .git, etc.)
- Vendor minified files, backups (*.bak*, *.backup, backup_before_*)
- hesabix-api.postman_collection.json & 02_dafeir_siteasli_wordpress_sample.sql
Produces clean code bundle with line numbers for AI analysis.
"""

import os
import sys
import shutil
from pathlib import Path

# Fix Windows console encoding for Persian/Unicode
if sys.platform == 'win32':
    try:
        sys.stdout.reconfigure(encoding='utf-8')
        sys.stderr.reconfigure(encoding='utf-8')
    except Exception:
        pass

# Only these top-level project folders are permitted
ALLOWED_TOP_DIRS = {
    'database',
    'central_api',
    'hesabix',
    'pachin_ui',
    'pachin_agent'
}

# Directories to exclude anywhere in tree
EXCLUDE_DIRS = {
    '.git',
    'wordpress',
    'app',
    'tests',             # Excluded from Repomix bundle as requested (kept on disk)
    '__pycache__',
    'node_modules',
    '.venv',
    'venv',
    '.idea',
    '.vscode',
    'backup_before_ui_cat_tags_1405-07-09'
}

# Extensions to strictly exclude (including all CSS and JS as requested)
EXCLUDE_EXTENSIONS = {
    '.css', '.js',
    '.apk', '.png', '.jpg', '.jpeg', '.gif', '.ico', '.svg',
    '.pdf', '.woff', '.woff2', '.ttf', '.eot', '.otf',
    '.zip', '.rar', '.7z', '.tar', '.gz',
    '.exe', '.dll', '.so', '.dylib', '.pyc', '.docx'
}

# Specific files to ignore
EXCLUDE_FILES = {
    'hesabix-api.postman_collection.json',
    '02_dafeir_siteasli_wordpress_sample.sql',
    'pachin_codebase_repomix.md',
    'pachin_codebase_repomix.txt',
    'pachin_codebase_repomix_nosql.md',
    'pachin_codebase_repomix_nosql.txt',
    'pachin_codebase_optimized.md',
    'pachin_codebase_optimized.txt',
    'build_repomix.py',
    'repomix.config.json'
}

def is_minified_or_backup(filename: str) -> bool:
    """Ignore minified vendor libraries and backup files."""
    fn_lower = filename.lower()
    if '.min.' in fn_lower:
        return True
    if fn_lower.endswith('.bak') or '.bak_' in fn_lower or fn_lower.endswith('.backup'):
        return True
    return False

def collect_files(root_dir: str, include_database: bool = True):
    """Collect valid text files from allowed directories and root docs."""
    collected = []
    for root, dirs, files in os.walk(root_dir):
        # Filter directories
        rel_root = os.path.relpath(root, root_dir)
        parts = rel_root.split(os.sep) if rel_root != '.' else []
        
        # Check top-level directory constraint
        if len(parts) >= 1:
            top_dir = parts[0]
            if top_dir not in ALLOWED_TOP_DIRS:
                dirs[:] = []
                continue
            if not include_database and top_dir == 'database':
                dirs[:] = []
                continue

        # Prune excluded directories
        dirs[:] = [d for d in dirs if d not in EXCLUDE_DIRS and not d.startswith('backup_before_')]
        if not include_database and 'database' in dirs:
            dirs.remove('database')

        for f in sorted(files):
            if f in EXCLUDE_FILES or is_minified_or_backup(f):
                continue
            ext = os.path.splitext(f)[1].lower()
            if ext in EXCLUDE_EXTENSIONS:
                continue
            full_path = os.path.join(root, f)
            rel_path = os.path.relpath(full_path, root_dir).replace('\\', '/')
            collected.append((full_path, rel_path))
    return collected

def generate_tree_lines(files: list[tuple[str, str]]) -> list[str]:
    """Build a directory tree view directly from collected relative paths."""
    tree = {}
    for _, rel_path in files:
        parts = rel_path.split('/')
        curr = tree
        for part in parts:
            curr = curr.setdefault(part, {})

    def render(node, prefix=""):
        lines = []
        entries = sorted(node.keys(), key=lambda k: (len(node[k]) == 0, k.lower()))
        for i, name in enumerate(entries):
            is_last = (i == len(entries) - 1)
            connector = "└── " if is_last else "├── "
            lines.append(f"{prefix}{connector}{name}")
            sub_prefix = prefix + ("    " if is_last else "│   ")
            if node[name]:
                lines.extend(render(node[name], sub_prefix))
        return lines

    return render(tree)

def bundle_codebase(output_file: str, include_database: bool = True, with_line_numbers: bool = True):
    workspace_root = os.path.abspath(os.path.dirname(__file__))
    files = collect_files(workspace_root, include_database=include_database)
    
    tag = "with Database" if include_database else "No-SQL"
    print(f"Bundling [{tag}]: {len(files)} files...")
    
    tree_lines = generate_tree_lines(files)
    
    with open(output_file, 'w', encoding='utf-8', errors='ignore') as out:
        out.write("================================================================\n")
        out.write(f"Pachin Codebase Consolidated Bundle (Repomix Optimized - {tag})\n")
        out.write("================================================================\n\n")
        out.write("## File Summary\n\n")
        out.write("Purpose:\n")
        out.write("--------\n")
        out.write("Clean representation of the Pachin distribution platform codebase for AI analysis.\n")
        out.write("Strictly includes only allowed backend folders and eliminates non-essential UI assets.\n\n")
        out.write("Scope:\n")
        out.write(f"- Allowed Folders: {', '.join(sorted(ALLOWED_TOP_DIRS if include_database else (ALLOWED_TOP_DIRS - {'database'})))}\n")
        out.write("- Excluded: wordpress, app, .git, vendor files\n")
        out.write("- Excluded Asset Types: All CSS (.css), All JS (.js), Images, Binaries (.apk, .pdf, fonts)\n")
        out.write("- Excluded Data Dumps: hesabix-api.postman_collection.json, 02_dafeir_siteasli_wordpress_sample.sql\n")
        out.write(f"- Total Files Included: {len(files)}\n\n")
        
        out.write("## Directory Structure\n")
        out.write("```\n")
        out.write(".\n")
        for line in tree_lines:
            out.write(line + "\n")
        out.write("```\n\n")
        
        out.write("## File Index\n")
        out.write("| # | Relative Path | Size |\n")
        out.write("|---|---------------|------|\n")
        for i, (full_p, rel_p) in enumerate(files, 1):
            sz_kb = os.path.getsize(full_p) / 1024
            out.write(f"| {i} | `{rel_p}` | {sz_kb:.1f} KB |\n")
        out.write("\n\n")
        
        out.write("================================================================\n")
        out.write("Repository Files\n")
        out.write("================================================================\n\n")
        
        lang_map = {
            'php': 'php', 'py': 'python', 'json': 'json',
            'sql': 'sql', 'md': 'markdown', 'cs': 'csharp',
            'html': 'html', 'txt': 'text'
        }

        for i, (full_p, rel_p) in enumerate(files, 1):
            try:
                with open(full_p, 'r', encoding='utf-8', errors='replace') as infile:
                    content_lines = infile.readlines()
            except Exception:
                continue
                
            out.write("================================================================\n")
            out.write(f"File: {rel_p}\n")
            out.write("================================================================\n")
            
            ext = os.path.splitext(rel_p)[1].lstrip('.').lower()
            lang = lang_map.get(ext, '')
            out.write(f"```{lang}\n")
            
            if with_line_numbers:
                for line_num, line_str in enumerate(content_lines, 1):
                    out.write(f"{line_num}: {line_str}")
                if content_lines and not content_lines[-1].endswith('\n'):
                    out.write("\n")
            else:
                out.writelines(content_lines)
                if content_lines and not content_lines[-1].endswith('\n'):
                    out.write("\n")
                    
            out.write("```\n\n")

    file_size_mb = os.path.getsize(output_file) / (1024 * 1024)
    print(f"Generated: {output_file} ({file_size_mb:.2f} MB)")

    txt_output = os.path.splitext(output_file)[0] + '.txt'
    shutil.copyfile(output_file, txt_output)
    print(f"Generated text copy: {txt_output}")

if __name__ == '__main__':
    base_dir = os.path.dirname(__file__)
    
    # 1. Main optimized bundle (database included, all CSS/JS/images/binaries excluded)
    main_bundle = os.path.join(base_dir, 'pachin_codebase_repomix.md')
    bundle_codebase(main_bundle, include_database=True, with_line_numbers=True)
    
    # 2. NoSQL ultra-light bundle (database excluded as well)
    nosql_bundle = os.path.join(base_dir, 'pachin_codebase_repomix_nosql.md')
    bundle_codebase(nosql_bundle, include_database=False, with_line_numbers=True)
