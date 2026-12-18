import { Router } from 'express';
import { db } from '../db/index.js';
import { requireAuth, AuthRequest } from '../middleware/auth.js';

const router = Router();

function formatArticle(row: any) {
  if (!row) return null;
  return {
    id: row.id,
    slug: row.slug,
    title: row.title,
    excerpt: row.excerpt,
    category: row.category,
    subcategory: row.subcategory,
    date: row.date,
    readTime: row.read_time,
    image: row.image,
    featured: Boolean(row.featured),
    trendingRank: row.trending_rank,
    author: {
      name: row.author_name,
      avatar: row.author_avatar,
      role: row.author_role
    },
    quote: row.quote,
    tags: JSON.parse(row.tags_json || '[]'),
    content: JSON.parse(row.content_json || '[]'),
    htmlContent: row.html_content || null,
    focusKeyword: row.focus_keyword || '',
    metaTitle: row.meta_title || row.title,
    metaDescription: row.meta_description || row.excerpt,
    canonicalUrl: row.canonical_url || '',
    noIndex: Boolean(row.no_index),
    ogImage: row.og_image || row.image,
    seoScore: row.seo_score ?? 85,
    readabilityScore: row.readability_score ?? 90,
    viewsCount: row.views_count,
    likesCount: row.likes_count,
    hasAffiliateLinks: Boolean(row.has_affiliate_links),
    affiliateDisclosure: row.affiliate_disclosure_custom || '',
    published: Boolean(row.published),
    createdAt: row.created_at,
    updatedAt: row.updated_at
  };
}

function slugify(text: string): string {
  return text
    .toLowerCase()
    .replace(/[^\w\s-]/g, '')
    .trim()
    .replace(/[\s_-]+/g, '-');
}

// GET /api/posts
router.get('/', (req, res) => {
  const { category, subcategory, tag, q, featured, sort, status = 'published', limit = 50, page = 1 } = req.query;

  let query = 'SELECT * FROM articles WHERE 1=1';
  let countQuery = 'SELECT COUNT(*) as total FROM articles WHERE 1=1';
  const params: any[] = [];
  const countParams: any[] = [];

  if (status === 'published') {
    query += ' AND published = 1';
    countQuery += ' AND published = 1';
  } else if (status === 'draft') {
    query += ' AND published = 0';
    countQuery += ' AND published = 0';
  }

  if (category) {
    query += ' AND category = ?';
    countQuery += ' AND category = ?';
    params.push(category);
    countParams.push(category);
  }

  if (subcategory) {
    query += ' AND subcategory = ?';
    countQuery += ' AND subcategory = ?';
    params.push(subcategory);
    countParams.push(subcategory);
  }

  if (featured === '1' || featured === 'true') {
    query += ' AND featured = 1';
    countQuery += ' AND featured = 1';
  }

  if (q) {
    query += ' AND (title LIKE ? OR excerpt LIKE ? OR tags_json LIKE ?)';
    countQuery += ' AND (title LIKE ? OR excerpt LIKE ? OR tags_json LIKE ?)';
    const search = `%${q}%`;
    params.push(search, search, search);
    countParams.push(search, search, search);
  }

  if (tag) {
    query += ' AND tags_json LIKE ?';
    countQuery += ' AND tags_json LIKE ?';
    params.push(`%"${tag}"%`);
    countParams.push(`%"${tag}"%`);
  }

  // Sorting
  if (sort === 'popular') {
    query += ' ORDER BY views_count DESC';
  } else if (sort === 'trending') {
    query += ' ORDER BY trending_rank ASC NULLS LAST, likes_count DESC';
  } else {
    query += ' ORDER BY created_at DESC';
  }

  // Pagination
  const pageNum = Math.max(1, parseInt(page as string) || 1);
  const limitNum = Math.max(1, Math.min(100, parseInt(limit as string) || 50));
  const offset = (pageNum - 1) * limitNum;

  query += ' LIMIT ? OFFSET ?';
  params.push(limitNum, offset);

  const rows = db.prepare(query).all(...params);
  const articles = rows.map(formatArticle);

  // Total count
  const { total } = db.prepare(countQuery).get(...countParams) as { total: number };

  res.json({
    articles,
    pagination: {
      total,
      page: pageNum,
      limit: limitNum,
      totalPages: Math.ceil(total / limitNum)
    }
  });
});

// GET /api/posts/:slugOrId
router.get('/:slugOrId', (req, res) => {
  const { slugOrId } = req.params;

  let row = db.prepare('SELECT * FROM articles WHERE slug = ?').get(slugOrId);
  if (!row) {
    row = db.prepare('SELECT * FROM articles WHERE id = ?').get(slugOrId);
  }

  if (!row) {
    return res.status(404).json({ error: 'Article not found' });
  }

  // Automatically increment view count
  db.prepare('UPDATE articles SET views_count = views_count + 1 WHERE id = ?').run((row as any).id);

  // Fetch comments for this article
  const comments = db.prepare("SELECT * FROM comments WHERE article_id = ? AND status = 'approved' ORDER BY created_at DESC").all((row as any).id);

  res.json({
    article: {
      ...formatArticle(row),
      viewsCount: (row as any).views_count + 1
    },
    comments
  });
});

// POST /api/posts/:id/like
router.post('/:id/like', (req, res) => {
  const { id } = req.params;
  const result = db.prepare('UPDATE articles SET likes_count = likes_count + 1 WHERE id = ?').run(id);

  if (result.changes === 0) {
    return res.status(404).json({ error: 'Article not found' });
  }

  const row = db.prepare('SELECT likes_count FROM articles WHERE id = ?').get(id) as { likes_count: number };
  res.json({ likesCount: row.likes_count });
});

// POST /api/posts (Admin Protected)
router.post('/', requireAuth, (req: AuthRequest, res) => {
  const {
    title,
    excerpt,
    category,
    subcategory,
    image,
    content,
    htmlContent,
    tags = [],
    quote,
    featured = false,
    published = true,
    focusKeyword = '',
    metaTitle = '',
    metaDescription = '',
    canonicalUrl = '',
    noIndex = false,
    ogImage = '',
    seoScore = 85,
    readabilityScore = 90,
    hasAffiliateLinks = false,
    affiliateDisclosure = null
  } = req.body;

  if (!title || !category || !subcategory || !image) {
    return res.status(400).json({ error: 'Title, category, subcategory, and image are required' });
  }

  const id = 'post-' + Date.now();
  let slug = slugify(title);

  // Check if slug exists
  const existing = db.prepare('SELECT id FROM articles WHERE slug = ?').get(slug);
  if (existing) {
    slug = `${slug}-${Math.floor(Math.random() * 1000)}`;
  }

  const contentArray = Array.isArray(content) ? content : [content || excerpt];
  const totalWords = (htmlContent ? htmlContent.replace(/<[^>]+>/g, ' ') : contentArray.join(' ')).split(/\s+/).filter(Boolean).length;
  const readTime = `${Math.max(3, Math.ceil(totalWords / 180))} min read`;

  const date = new Intl.DateTimeFormat('en-US', { month: 'short', day: 'numeric', year: 'numeric' }).format(new Date());

  const stmt = db.prepare(`
    INSERT INTO articles (
      id, slug, title, excerpt, category, subcategory, date, read_time,
      image, featured, author_name, author_avatar, author_role,
      quote, tags_json, content_json, html_content,
      focus_keyword, meta_title, meta_description, canonical_url,
      no_index, og_image, seo_score, readability_score,
      views_count, likes_count, published, has_affiliate_links, affiliate_disclosure_custom
    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, ?, ?)
  `);

  const userRow = db
    .prepare('SELECT name, avatar FROM users WHERE LOWER(email) = LOWER(?) LIMIT 1')
    .get(req.user?.email || '') as { name?: string; avatar?: string } | undefined;

  stmt.run(
    id,
    slug,
    title,
    excerpt || title,
    category,
    subcategory,
    date,
    readTime,
    image,
    featured ? 1 : 0,
    userRow?.name?.trim() || (req.user?.email === 'admin@toufiqmotion.com' ? 'Toufiq Motion' : 'Editorial Team'),
    userRow?.avatar?.trim() || '',
    'Founder & Travel Photographer',
    quote || null,
    JSON.stringify(tags),
    JSON.stringify(contentArray),
    htmlContent || null,
    focusKeyword,
    metaTitle || title,
    metaDescription || excerpt,
    canonicalUrl || `https://toufiqmotion.com/article/${slug}`,
    noIndex ? 1 : 0,
    ogImage || image,
    seoScore,
    readabilityScore,
    published ? 1 : 0,
    hasAffiliateLinks ? 1 : 0,
    affiliateDisclosure || null
  );

  const created = db.prepare('SELECT * FROM articles WHERE id = ?').get(id);
  res.status(201).json({ article: formatArticle(created) });
});

// PUT /api/posts/:id (Admin Protected)
router.put('/:id', requireAuth, (req: AuthRequest, res) => {
  const { id } = req.params;
  const {
    title,
    excerpt,
    category,
    subcategory,
    image,
    content,
    htmlContent,
    tags,
    quote,
    featured,
    published,
    focusKeyword,
    metaTitle,
    metaDescription,
    canonicalUrl,
    noIndex,
    ogImage,
    seoScore,
    readabilityScore,
    hasAffiliateLinks,
    affiliateDisclosure
  } = req.body;

  const existing = db.prepare('SELECT * FROM articles WHERE id = ?').get(id) as any;
  if (!existing) {
    return res.status(404).json({ error: 'Article not found' });
  }

  const updatedTags = tags ? JSON.stringify(tags) : existing.tags_json;
  const updatedContent = content ? JSON.stringify(Array.isArray(content) ? content : [content]) : existing.content_json;

  db.prepare(`
    UPDATE articles SET
      title = COALESCE(?, title),
      excerpt = COALESCE(?, excerpt),
      category = COALESCE(?, category),
      subcategory = COALESCE(?, subcategory),
      image = COALESCE(?, image),
      quote = COALESCE(?, quote),
      featured = COALESCE(?, featured),
      published = COALESCE(?, published),
      tags_json = ?,
      content_json = ?,
      html_content = COALESCE(?, html_content),
      focus_keyword = COALESCE(?, focus_keyword),
      meta_title = COALESCE(?, meta_title),
      meta_description = COALESCE(?, meta_description),
      canonical_url = COALESCE(?, canonical_url),
      no_index = COALESCE(?, no_index),
      og_image = COALESCE(?, og_image),
      seo_score = COALESCE(?, seo_score),
      readability_score = COALESCE(?, readability_score),
      has_affiliate_links = COALESCE(?, has_affiliate_links),
      affiliate_disclosure_custom = COALESCE(?, affiliate_disclosure_custom),
      updated_at = CURRENT_TIMESTAMP
    WHERE id = ?
  `).run(
    title,
    excerpt,
    category,
    subcategory,
    image,
    quote,
    featured !== undefined ? (featured ? 1 : 0) : existing.featured,
    published !== undefined ? (published ? 1 : 0) : existing.published,
    updatedTags,
    updatedContent,
    htmlContent,
    focusKeyword,
    metaTitle,
    metaDescription,
    canonicalUrl,
    noIndex !== undefined ? (noIndex ? 1 : 0) : existing.no_index,
    ogImage,
    seoScore,
    readabilityScore,
    hasAffiliateLinks !== undefined ? (hasAffiliateLinks ? 1 : 0) : existing.has_affiliate_links,
    affiliateDisclosure !== undefined ? affiliateDisclosure : existing.affiliate_disclosure_custom,
    id
  );

  const updated = db.prepare('SELECT * FROM articles WHERE id = ?').get(id);
  res.json({ article: formatArticle(updated) });
});

// DELETE /api/posts/:id (Admin Protected)
router.delete('/:id', requireAuth, (req: AuthRequest, res) => {
  const { id } = req.params;
  const result = db.prepare('DELETE FROM articles WHERE id = ?').run(id);

  if (result.changes === 0) {
    return res.status(404).json({ error: 'Article not found' });
  }

  res.json({ success: true, message: 'Article deleted successfully' });
});

export default router;
